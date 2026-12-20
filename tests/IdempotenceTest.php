<?php

namespace WildFoundry\CodeWeaver\Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Orchestra\Testbench\TestCase;
use WildFoundry\CodeWeaver\Compiler\CompilerPipeline;
use WildFoundry\CodeWeaver\Models\BuilderCompilation;
use WildFoundry\CodeWeaver\Providers\CodeWeaverServiceProvider;
use WildFoundry\CodeWeaver\Services\SchemaProcessor;

/**
 * Lot E — Idempotence (CCT §7.2, §15.3):
 * deterministic compilation, no-op recompilation without effective change,
 * custom child classes preserved across recompiles.
 */
class IdempotenceTest extends TestCase
{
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

        $this->cleanGeneratedArtifacts();

        $this->artisan('db:wipe', ['--database' => 'testing']);
        $this->loadLaravelMigrations(['--database' => 'testing']);
        Artisan::call('migrate', ['--database' => 'testing']);
    }

    protected function tearDown(): void
    {
        $this->cleanGeneratedArtifacts();

        parent::tearDown();
    }

    /** @test */
    public function test_recompilation_without_change_is_a_no_op(): void
    {
        $uuid = $this->compile()->entity->id;

        $files          = $this->generatedFiles();
        $contentsBefore = $this->contentsOf($files);
        $migrationsBefore = $this->migrationFiles();

        // Identical re-save of the persisted schema (the real "no change" flow).
        $result = $this->compile(entityUuid: $uuid);

        $this->assertTrue($result->wasNoOp(), 'Unchanged recompilation must be a no-op (CCT §7.2).');
        $this->assertSame($migrationsBefore, $this->migrationFiles(), 'No migration file may be generated.');
        $this->assertSame($contentsBefore, $this->contentsOf($files), 'No generated file may be modified.');

        $compilation = BuilderCompilation::query()->orderByDesc('id')->first();
        $this->assertNotNull($compilation);
        $this->assertSame(1, BuilderCompilation::count(), 'A no-op must not append a compilation record.');
        $this->assertNotEmpty($compilation->schema_hash);
        $this->assertNotEmpty($compilation->generated_code_hash);
        $this->assertNotEmpty($compilation->files);
    }

    /** @test */
    public function test_forced_recompilation_is_deterministic(): void
    {
        $this->compile();
        $contentsBefore = $this->contentsOf($this->generatedFiles());
        $migrationsBefore = $this->migrationFiles();

        $result = app(CompilerPipeline::class)->run(
            $this->definition(),
            runMigrate: true,
            force: true,
        );

        $this->assertFalse($result->wasNoOp());
        $this->assertSame($contentsBefore, $this->contentsOf($this->generatedFiles()), 'Two compilations of the same input must be byte-identical.');
        $this->assertSame($migrationsBefore, $this->migrationFiles(), 'Unchanged schema must not produce a new migration.');
        $this->assertSame(2, BuilderCompilation::count());
    }

    /** @test */
    public function test_custom_child_classes_are_preserved_across_recompiles(): void
    {
        $uuid = $this->compile()->entity->id;

        $childModel     = base_path('app/Models/Invoice.php');
        $childComponent = base_path('app/Livewire/Invoices/IndexInvoices.php');

        $this->addCustomMethod($childModel, 'customModelLogic');
        $this->addCustomMethod($childComponent, 'customComponentLogic');

        // Schema change (new field) triggers a full recompile.
        $schema             = app(SchemaProcessor::class)->loadSchemaArray($uuid);
        $schema['fields'][] = ['name' => 'total', 'type' => 'integer', 'nullable' => true];
        $this->compile($schema);

        $model = file_get_contents($childModel);
        $this->assertStringContainsString('customModelLogic', $model, 'Custom child model must survive the recompile.');
        $this->assertStringContainsString('extends BaseInvoice', $model);

        $component = file_get_contents($childComponent);
        $this->assertStringContainsString('customComponentLogic', $component, 'Custom child component must survive the recompile.');

        $base = file_get_contents(base_path('app/CodeWeaver/Generated/Models/BaseInvoice.php'));
        $this->assertStringContainsString("'total'", $base, 'The Base model must carry the new field.');

        // The testbench skeleton has no composer PSR-4 mapping for App\:
        // load the child class directly (a real host autoloads it normally).
        $baseModel = base_path('app/CodeWeaver/Generated/Models/BaseInvoice.php');
        if (! class_exists(\App\CodeWeaver\Generated\Models\BaseInvoice::class)) {
            require $baseModel;
        }
        if (! class_exists(\App\Models\Invoice::class)) {
            require $childModel;
        }

        $this->assertSame('preserved', (new \App\Models\Invoice())->customModelLogic());
    }

    /** @test */
    public function test_routes_point_to_the_child_classes(): void
    {
        $this->compile();

        $routes = file_get_contents(base_path('routes/codeweaver.php'));
        $this->assertStringContainsString('\App\Livewire\Invoices\IndexInvoices::class', $routes);
        $this->assertStringContainsString('\App\Livewire\Invoices\CreateInvoice::class', $routes);
        $this->assertStringContainsString('\App\Livewire\Invoices\EditInvoice::class', $routes);
    }

    /** @test */
    public function test_drifted_generated_file_triggers_a_full_recompile(): void
    {
        $uuid = $this->compile()->entity->id;

        $basePath = base_path('app/CodeWeaver/Generated/Models/BaseInvoice.php');
        File::put($basePath, str_replace("'invoice_number'", "'tampered'", file_get_contents($basePath)));

        $result = $this->compile(entityUuid: $uuid);

        $this->assertFalse($result->wasNoOp(), 'A drifted generated file must force a recompile.');
        $this->assertStringContainsString("'invoice_number'", file_get_contents($basePath), 'The recompile must restore the generated content.');
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function compile(?array $schema = null, ?string $entityUuid = null): \WildFoundry\CodeWeaver\Compiler\CompilationResult
    {
        /** @var SchemaProcessor $processor */
        $processor = app(SchemaProcessor::class);

        $data = $schema
            ?? ($entityUuid !== null ? $processor->loadSchemaArray($entityUuid) : $this->invoiceSchema([
                ['name' => 'invoice_number', 'type' => 'string'],
            ]));

        $definition = $processor->save($data);

        /** @var CompilerPipeline $pipeline */
        $pipeline = app(CompilerPipeline::class);

        return $pipeline->run($definition, runMigrate: true);
    }

    /** Inserts a custom method inside the last class brace of a child file. */
    private function addCustomMethod(string $path, string $method): void
    {
        $content = file_get_contents($path);

        $method = <<<PHP

            public function {$method}(): string
            {
                return 'preserved';
            }

        PHP;

        $updated = preg_replace('/\}\s*$/', $method . "}\n", $content);
        File::put($path, $updated);
    }

    private function definition(): \WildFoundry\CodeWeaver\Data\EntityDefinition
    {
        return app(SchemaProcessor::class)->load('Invoice');
    }

    private function invoiceSchema(array $fields): array
    {
        return [
            'entity' => ['name' => 'Invoice', 'table' => 'invoices', 'module_type' => 'standard'],
            'fields' => $fields,
        ];
    }

    /**
     * Every file belonging to the generated set of the Invoice entity.
     *
     * @return string[]
     */
    private function generatedFiles(): array
    {
        return [
            base_path('app/CodeWeaver/Generated/Models/BaseInvoice.php'),
            base_path('app/Models/Invoice.php'),
            base_path('app/CodeWeaver/Generated/Http/Livewire/Invoices/BaseIndexInvoices.php'),
            base_path('app/CodeWeaver/Generated/Http/Livewire/Invoices/BaseCreateInvoice.php'),
            base_path('app/CodeWeaver/Generated/Http/Livewire/Invoices/BaseEditInvoice.php'),
            base_path('app/Livewire/Invoices/IndexInvoices.php'),
            base_path('app/Livewire/Invoices/CreateInvoice.php'),
            base_path('app/Livewire/Invoices/EditInvoice.php'),
            base_path('resources/views/builder-generated/invoices/index.blade.php'),
            base_path('resources/views/builder-generated/invoices/create.blade.php'),
            base_path('resources/views/builder-generated/invoices/edit.blade.php'),
            base_path('routes/codeweaver.php'),
        ];
    }

    /**
     * @param  string[] $files
     * @return array<string, string>
     */
    private function contentsOf(array $files): array
    {
        $contents = [];

        foreach ($files as $file) {
            $contents[$file] = File::exists($file) ? file_get_contents($file) : '<missing>';
        }

        return $contents;
    }

    /**
     * @return string[]
     */
    private function migrationFiles(): array
    {
        return collect(glob(base_path('database/migrations/*invoices_table.php')) ?: [])
            ->map(fn (string $f) => basename($f))
            ->sort()
            ->values()
            ->all();
    }

    private function cleanGeneratedArtifacts(): void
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
    }
}
