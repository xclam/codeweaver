<?php

namespace WildFoundry\CodeWeaver\Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Orchestra\Testbench\TestCase;
use WildFoundry\CodeWeaver\Compiler\CompilerPipeline;
use WildFoundry\CodeWeaver\Data\CwappManifest;
use WildFoundry\CodeWeaver\Models\BuilderEntity;
use WildFoundry\CodeWeaver\Providers\CodeWeaverServiceProvider;
use WildFoundry\CodeWeaver\Services\CwappExporter;
use WildFoundry\CodeWeaver\Services\CwappImporter;
use WildFoundry\CodeWeaver\Services\SchemaProcessor;
use WildFoundry\CodeWeaver\Models\BuilderMenu;
use ZipArchive;

/**
 * Lot F — .cwapp export/import (CCT §8, §15.3):
 * module-wide packages, validation without execution, per-file hashes,
 * conflict detection, Zip Slip protection.
 */
class CwappTest extends TestCase
{
    private string $archivePath;

    protected function getPackageProviders($app): array
    {
        return [
            \Livewire\LivewireServiceProvider::class,
            CodeWeaverServiceProvider::class,
        ];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('app.key', 'base64:2fl+Ktvkfl+Fuz4Qp/A75G2RTiWVA/ZoKZvp6fiiM10=');

        $app['config']->set('database.connections.testing', [
            'driver'    => env('DB_TEST_DRIVER', 'sqlite'),
            'database'  => env('DB_TEST_DATABASE', ':memory:'),
            'host'      => env('DB_HOST', '127.0.0.1'),
            'port'      => env('DB_PORT', '3306'),
            'username'  => env('DB_USERNAME', 'root'),
            'password'  => env('DB_PASSWORD', ''),
            'charset'   => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix'    => '',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->archivePath = sys_get_temp_dir() . '/cwapp-test-' . uniqid() . '.cwapp';

        $this->resetInstallation();
    }

    protected function tearDown(): void
    {
        @unlink($this->archivePath);

        $this->resetInstallation();

        parent::tearDown();
    }

    /** @test */
    public function test_export_builds_a_valid_module_package(): void
    {
        $this->compileInvoice();

        $result = app(CwappExporter::class)->export(moduleName: 'Invoicing', targetPath: $this->archivePath);

        $this->assertFileExists($this->archivePath);

        $zip = new ZipArchive();
        $zip->open($this->archivePath, ZipArchive::RDONLY);
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[] = $zip->getNameIndex($i);
        }

        $manifest = CwappManifest::fromArray(json_decode($zip->getFromName('manifest.json'), true, 512, JSON_THROW_ON_ERROR));
        $zip->close();

        $this->assertSame('Invoicing', $manifest->moduleName);
        $this->assertSame(CwappManifest::FORMAT_VERSION, $manifest->formatVersion);
        $this->assertSame(1, count($manifest->entities));
        $this->assertTrue($manifest->entities[0]['compiled'], 'The package carries the compiled schema reference.');
        $this->assertNotEmpty($manifest->entities[0]['menu'], 'The package carries the menu metadata.');

        // Archive layout: manifest + schemas + views only — no children, nothing else.
        foreach ($entries as $entry) {
            $this->assertMatchesRegularExpression('/^(manifest\.json|schemas\/|resources\/)/', $entry);
        }

        // Per-file hashes are correct.
        $zip->open($this->archivePath, ZipArchive::RDONLY);
        foreach ($manifest->files as $file) {
            $this->assertSame($file['hash'], hash('sha256', (string) $zip->getFromName($file['path'])), "Hash mismatch for {$file['path']}");
            $this->assertFalse($file['executable'], 'No executable file without --with-children.');
        }
        $zip->close();
    }

    /** @test */
    public function test_validation_writes_nothing_on_a_clean_target(): void
    {
        $this->compileInvoice();
        app(CwappExporter::class)->export(moduleName: 'Invoicing', targetPath: $this->archivePath);

        // Simulate a fresh installation.
        $this->resetInstallation();

        $before = [
            'entities' => BuilderEntity::count(),
            'schemas'  => glob(storage_path('codeweaver/schemas/*.json')) ?: [],
            'views'    => glob(resource_path('views/builder-generated')) ?: [],
        ];

        $report = app(CwappImporter::class)->validate($this->archivePath);

        $this->assertTrue($report['ok'], 'Conflicts: ' . implode(' | ', array_merge($report['errors'], $report['conflicts'])));
        $this->assertSame([], $report['errors']);
        $this->assertSame([], $report['conflicts']);

        $this->assertSame($before['entities'], BuilderEntity::count(), 'Validation must not import anything (CCT §8.2).');
        $this->assertSame($before['schemas'], glob(storage_path('codeweaver/schemas/*.json')) ?: []);
        $this->assertSame($before['views'], glob(resource_path('views/builder-generated')) ?: []);
    }

    /** @test */
    public function test_apply_imports_declarative_content_then_target_compiles(): void
    {
        $this->compileInvoice();
        app(CwappExporter::class)->export(moduleName: 'Invoicing', targetPath: $this->archivePath);

        $this->resetInstallation();

        $report = app(CwappImporter::class)->apply($this->archivePath);

        $this->assertTrue($report['ok']);
        $this->assertTrue($report['applied']);

        $entity = BuilderEntity::query()->sole();
        $this->assertSame('Invoice', $entity->name);
        $this->assertSame('draft', $entity->status, 'Imported entities are drafts: the target compiles with its own pipeline.');

        $this->assertFileExists(storage_path('codeweaver/schemas/' . $entity->uuid . '.schema.json'));
        $this->assertFileExists(resource_path('views/builder-generated/invoices/index.blade.php'));

        $menu = BuilderMenu::query()->where('entity', 'Invoice')->first();
        $this->assertNotNull($menu, 'Menu metadata imported.');

        // No executable file was imported without --with-children.
        $this->assertFileDoesNotExist(base_path('app/Models/Invoice.php'));
        $this->assertFileDoesNotExist(base_path('app/CodeWeaver/Generated/Models/BaseInvoice.php'));

        // The target compiles on its own (pipeline + differential migration).
        $definition = app(SchemaProcessor::class)->loadFromEntity($entity);
        $result     = app(CompilerPipeline::class)->run($definition, runMigrate: true);

        $this->assertFileExists($result->migrationPath());
        $this->assertFileExists(base_path('app/Models/Invoice.php'));
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('invoices'));
    }

    /** @test */
    public function test_conflicts_are_detected_and_block_the_import(): void
    {
        $this->compileInvoice();
        app(CwappExporter::class)->export(moduleName: 'Invoicing', targetPath: $this->archivePath);

        // Import into the same installation: entity uuid, name and table all conflict.
        $report = app(CwappImporter::class)->validate($this->archivePath);

        $this->assertFalse($report['ok']);
        $this->assertNotEmpty($report['conflicts']);
        $this->assertSame(0, BuilderEntity::query()->where('name', '!=', 'Invoice')->count());

        $types = implode("\n", $report['conflicts']);
        $this->assertStringContainsString('entity_uuid_exists', $types);
        $this->assertStringContainsString('entity_name_exists', $types);
        $this->assertStringContainsString('table_exists', $types);

        // Apply refuses to run on a conflicted package.
        $applied = app(CwappImporter::class)->apply($this->archivePath);
        $this->assertFalse($applied['ok']);
        $this->assertFalse($applied['applied']);
    }

    /** @test */
    public function test_child_classes_are_never_silently_overwritten(): void
    {
        $this->compileInvoice();

        $childModel = base_path('app/Models/Invoice.php');
        $custom     = file_get_contents($childModel) . "\n// custom marker\n";
        File::put($childModel, $custom);

        app(CwappExporter::class)->export(moduleName: 'Invoicing', withChildren: true, targetPath: $this->archivePath);

        $report = app(CwappImporter::class)->apply($this->archivePath);

        $this->assertFalse($report['ok'], 'A conflicting child class must block the import (CCT §8.2).');
        $this->assertStringContainsString('child_class_exists', implode("\n", $report['conflicts']));
        $this->assertFalse($report['applied']);
        $this->assertStringContainsString('// custom marker', file_get_contents($childModel), 'The custom child class was never touched.');
    }

    /** @test */
    public function test_zip_slip_archive_is_rejected(): void
    {
        $this->compileInvoice();
        app(CwappExporter::class)->export(moduleName: 'Invoicing', targetPath: $this->archivePath);

        $tampered = sys_get_temp_dir() . '/cwapp-evil-' . uniqid() . '.cwapp';
        $this->rebuildArchiveWith($this->archivePath, $tampered, [
            'schemas/../../routes/evil.php' => "<?php // malicious\n",
        ]);

        $report = app(CwappImporter::class)->validate($tampered);

        $this->assertFalse($report['ok']);
        $this->assertStringContainsString('Unsafe path rejected', implode("\n", $report['errors']));
        $this->assertFileDoesNotExist(base_path('routes/evil.php'));

        @unlink($tampered);
    }

    /** @test */
    public function test_tampered_archive_fails_the_checksum_check(): void
    {
        $this->compileInvoice();
        app(CwappExporter::class)->export(moduleName: 'Invoicing', targetPath: $this->archivePath);

        $tampered = sys_get_temp_dir() . '/cwapp-tampered-' . uniqid() . '.cwapp';

        $zip = new ZipArchive();
        $zip->open($this->archivePath, ZipArchive::RDONLY);
        $contents = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            $contents[$name] = $zip->getFromName($name);
        }
        $zip->close();

        foreach ($contents as $name => $content) {
            if (str_starts_with($name, 'schemas/')) {
                $contents[$name] = str_replace('"invoice_number"', '"tampered_field"', $content);
            }
        }

        $zip->open($tampered, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($contents as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        $report = app(CwappImporter::class)->validate($tampered);

        $this->assertFalse($report['ok']);
        $this->assertStringContainsString('Checksum mismatch', implode("\n", $report['errors']));

        @unlink($tampered);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function compileInvoice(): \WildFoundry\CodeWeaver\Compiler\CompilationResult
    {
        $processor  = app(SchemaProcessor::class);
        $definition = $processor->save([
            'entity' => ['name' => 'Invoice', 'table' => 'invoices', 'module_type' => 'standard'],
            'fields' => [
                ['name' => 'invoice_number', 'type' => 'string'],
            ],
        ]);

        return app(CompilerPipeline::class)->run($definition, runMigrate: true);
    }

    /**
     * Simulates a fresh CodeWeaver installation: same host skeleton,
     * no package state, no generated artifacts, empty metadata tables.
     */
    private function resetInstallation(): void
    {
        foreach (glob(base_path('database/migrations/*invoices_table.php')) ?: [] as $file) {
            @unlink($file);
        }

        foreach (glob(base_path('app/Models/*.php')) ?: [] as $file) {
            if (str_contains((string) file_get_contents($file), 'Created by WildFoundry CodeWeaver')) {
                @unlink($file);
            }
        }

        foreach ([
            base_path('routes/codeweaver.php'),
            base_path('app/CodeWeaver/Generated'),
            base_path('app/Livewire'),
            base_path('resources/views/builder-generated'),
            storage_path('codeweaver'),
        ] as $path) {
            File::deleteDirectory($path);
            @unlink($path);
        }

        $this->artisan('db:wipe', ['--database' => 'testing']);
        $this->loadLaravelMigrations(['--database' => 'testing']);
        Artisan::call('migrate', ['--database' => 'testing']);
    }

    /**
     * Rebuilds an archive with extra (attacker-controlled) entries added
     * on top of the original ones, manifest unchanged.
     *
     * @param array<string, string> $extraEntries
     */
    private function rebuildArchiveWith(string $source, string $target, array $extraEntries): void
    {
        $zip = new ZipArchive();
        $zip->open($source, ZipArchive::RDONLY);
        $contents = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            $contents[$name] = $zip->getFromName($name);
        }
        $zip->close();

        foreach ($extraEntries as $name => $content) {
            $contents[$name] = $content;
        }

        $zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($contents as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
    }
}
