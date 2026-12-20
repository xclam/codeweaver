<?php

namespace WildFoundry\CodeWeaver\Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use WildFoundry\CodeWeaver\Compiler\CompilerPipeline;
use WildFoundry\CodeWeaver\Data\SchemaDiff;
use WildFoundry\CodeWeaver\Exceptions\UnsafeSchemaChangeException;
use WildFoundry\CodeWeaver\Models\BuilderEntity;
use WildFoundry\CodeWeaver\Models\BuilderMigrationLog;
use WildFoundry\CodeWeaver\Providers\CodeWeaverServiceProvider;
use WildFoundry\CodeWeaver\Services\SchemaDiffService;
use WildFoundry\CodeWeaver\Services\SchemaProcessor;

/**
 * Lot D — Differential schema changes (CCT §7.3, §15.3):
 * additions, UUID-based renames (data preserved), whitelisted safe
 * changes, destructive changes blocked, migration journal, immutable
 * migration history.
 */
class SchemaDiffTest extends TestCase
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

        // Remove leftover generated migrations BEFORE migrating: otherwise
        // a previous test's create_invoices_table.php resurrects the table
        // and the compiler wrongly takes the recompile (diff) path.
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

    private function cleanGeneratedArtifacts(): void
    {
        foreach (glob(base_path('database/migrations/*invoices_table.php')) ?: [] as $file) {
            @unlink($file);
        }

        foreach ([
            base_path('routes/codeweaver.php'),
            base_path('app/BuilderGenerated'),
            base_path('resources/views/builder-generated'),
            storage_path('codeweaver'),
        ] as $path) {
            File::deleteDirectory($path);
            @unlink($path);
        }
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function compile(array $schema, bool $migrate = true): \WildFoundry\CodeWeaver\Compiler\CompilationResult
    {
        /** @var SchemaProcessor $processor */
        $processor  = app(SchemaProcessor::class);
        $definition = $processor->save($schema);

        /** @var CompilerPipeline $pipeline */
        $pipeline = app(CompilerPipeline::class);

        return $pipeline->run($definition, runMigrate: $migrate);
    }

    private function invoiceSchema(array $fields, ?string $uuid = null): array
    {
        return array_filter([
            'id'     => $uuid,
            'entity' => ['name' => 'Invoice', 'table' => 'invoices', 'module_type' => 'standard'],
            'fields' => $fields,
        ], fn ($v) => $v !== null);
    }

    private function migrationFiles(): array
    {
        return collect(glob(base_path('database/migrations/*invoices_table.php')) ?: [])
            ->map(fn (string $f) => basename($f))
            ->sort()
            ->values()
            ->all();
    }

    // ── Tests ────────────────────────────────────────────────────────────────

    /** @test */
    public function test_first_compilation_creates_table_and_journals_it(): void
    {
        $result = $this->compile($this->invoiceSchema([
            ['name' => 'invoice_number', 'type' => 'string'],
        ]));

        $this->assertNotNull($result->migrationPath());
        $this->assertStringContainsString('create_invoices_table', $result->migrationPath());
        $this->assertTrue(Schema::hasTable('invoices'));

        $log = BuilderMigrationLog::query()->sole();
        $this->assertSame('create', $log->operation_type);
        $this->assertSame(BuilderMigrationLog::STATUS_MIGRATED, $log->status);
        $this->assertNull($log->error);
    }

    /** @test */
    public function test_fields_get_a_stable_uuid_persisted_in_the_schema(): void
    {
        /** @var SchemaProcessor $processor */
        $processor  = app(SchemaProcessor::class);
        $definition = $processor->save($this->invoiceSchema([
            ['name' => 'invoice_number', 'type' => 'string'],
        ]));

        $field = $definition->fields->first();
        $this->assertNotEmpty($field->uuid);

        // Reload from disk: the UUID must be the persisted one.
        $reloaded = $processor->loadFromEntity(
            BuilderEntity::where('uuid', $definition->id)->first()
        );
        $this->assertSame($field->uuid, $reloaded->fields->first()->uuid);
    }

    /** @test */
    public function test_recompile_without_changes_generates_no_migration(): void
    {
        $this->compile($this->invoiceSchema([
            ['name' => 'invoice_number', 'type' => 'string'],
        ]));

        $filesBefore = $this->migrationFiles();

        // Recompile the exact same schema (as last compiled).
        $entity     = BuilderEntity::where('name', 'Invoice')->first();
        $definition = app(SchemaProcessor::class)->loadFromEntity($entity);
        app(CompilerPipeline::class)->run($definition, runMigrate: true);

        $this->assertSame($filesBefore, $this->migrationFiles(), 'No new migration may be generated without an effective change.');
        $this->assertSame(1, BuilderMigrationLog::count());
    }

    /** @test */
    public function test_rename_by_uuid_preserves_data_and_never_drops(): void
    {
        /** @var SchemaProcessor $processor */
        $processor  = app(SchemaProcessor::class);
        $definition = $processor->save($this->invoiceSchema([
            ['name' => 'invoice_number', 'type' => 'string'],
        ]));
        app(CompilerPipeline::class)->run($definition, runMigrate: true);

        DB::table('invoices')->insert(['invoice_number' => 'INV-0001']);

        $uuid = $definition->fields->first()->uuid;
        $this->compile($this->invoiceSchema([
            ['uuid' => $uuid, 'name' => 'invoice_ref', 'type' => 'string'],
        ], $definition->id));

        // Column renamed, data preserved, no drop happened.
        $this->assertFalse(Schema::hasColumn('invoices', 'invoice_number'));
        $this->assertTrue(Schema::hasColumn('invoices', 'invoice_ref'));
        $this->assertSame('INV-0001', DB::table('invoices')->value('invoice_ref'));

        $alterMigration = file_get_contents(glob(base_path('database/migrations/*alter_invoices_table.php'))[0]);
        $this->assertStringContainsString("renameColumn('invoice_number', 'invoice_ref')", $alterMigration);
        $this->assertStringNotContainsString('dropColumn', $alterMigration);

        $log = BuilderMigrationLog::where('operation_type', 'alter')->sole();
        $this->assertSame(BuilderMigrationLog::STATUS_MIGRATED, $log->status);
        $this->assertSame('rename_field', $log->operations[0]['op']);
    }

    /** @test */
    public function test_field_removal_is_blocked_and_writes_nothing(): void
    {
        /** @var SchemaProcessor $processor */
        $processor  = app(SchemaProcessor::class);
        $definition = $processor->save($this->invoiceSchema([
            ['name' => 'invoice_number', 'type' => 'string'],
            ['name' => 'amount',         'type' => 'integer'],
        ]));
        app(CompilerPipeline::class)->run($definition, runMigrate: true);

        $filesBefore = $this->migrationFiles();
        $logsBefore  = BuilderMigrationLog::count();

        try {
            $this->compile($this->invoiceSchema([
                ['name' => 'invoice_number', 'type' => 'string'],
            ], $definition->id));
            $this->fail('Removing a field must be blocked (CCT §7.3).');
        } catch (UnsafeSchemaChangeException $e) {
            $this->assertStringContainsString("Field 'amount' was removed", $e->reason);
        }

        $this->assertSame($filesBefore, $this->migrationFiles(), 'A blocked diff must not write a migration.');
        $this->assertSame($logsBefore, BuilderMigrationLog::count(), 'A blocked diff must not journal a migration.');
    }

    /** @test */
    public function test_unsafe_type_change_is_blocked(): void
    {
        /** @var SchemaProcessor $processor */
        $processor  = app(SchemaProcessor::class);
        $definition = $processor->save($this->invoiceSchema([
            ['name' => 'invoice_number', 'type' => 'string'],
        ]));
        app(CompilerPipeline::class)->run($definition, runMigrate: true);

        try {
            $this->compile($this->invoiceSchema([
                ['uuid' => $definition->fields[0]->uuid, 'name' => 'invoice_number', 'type' => 'integer'],
            ], $definition->id));
            $this->fail('string → integer must be blocked (CCT §7.3).');
        } catch (UnsafeSchemaChangeException $e) {
            $this->assertStringContainsString('not a whitelisted', $e->reason);
        }
    }

    /** @test */
    public function test_safe_type_widening_is_generated_and_migrated(): void
    {
        /** @var SchemaProcessor $processor */
        $processor  = app(SchemaProcessor::class);
        $definition = $processor->save($this->invoiceSchema([
            ['name' => 'invoice_number', 'type' => 'string', 'length' => 255],
        ]));
        app(CompilerPipeline::class)->run($definition, runMigrate: true);


        DB::table('invoices')->insert(['invoice_number' => 'INV-0001']);

        $this->compile($this->invoiceSchema([
            ['uuid' => $definition->fields[0]->uuid, 'name' => 'invoice_number', 'type' => 'text'],
        ], $definition->id));

        $alterMigration = file_get_contents(glob(base_path('database/migrations/*alter_invoices_table.php'))[0]);
        $this->assertStringContainsString("->text('invoice_number')", $alterMigration);
        $this->assertStringContainsString('->change()', $alterMigration);

        fwrite(STDERR, "[DBG safe] sqlite_master invoices=" . preg_replace('/\s+/', ' ', DB::select("select sql from sqlite_master where name='invoices'")[0]->sql) . "\n");
        fwrite(STDERR, "[DBG safe] pdo_id=" . spl_object_id(DB::connection()->getPdo()) . "\n");
        fwrite(STDERR, "[DBG safe] logs=" . json_encode(BuilderMigrationLog::all()->map(fn($l) => [$l->migration_file, $l->status, $l->error])->all()) . "\n");
        // Data preserved through the type change.
        $this->assertSame('INV-0001', DB::table('invoices')->value('invoice_number'));
    }

    /** @test */
    public function test_adding_a_nullable_field_is_automatic(): void
    {
        /** @var SchemaProcessor $processor */
        $processor  = app(SchemaProcessor::class);
        $definition = $processor->save($this->invoiceSchema([
            ['name' => 'invoice_number', 'type' => 'string'],
        ]));
        app(CompilerPipeline::class)->run($definition, runMigrate: true);

        $this->compile($this->invoiceSchema([
            ['name' => 'invoice_number', 'type' => 'string'],
            ['name' => 'due_at',         'type' => 'date', 'nullable' => true],
        ], $definition->id));

        $this->assertTrue(Schema::hasColumn('invoices', 'due_at'));

        $log = BuilderMigrationLog::where('operation_type', 'alter')->sole();
        $this->assertSame('add_field', $log->operations[0]['op']);
    }

    /** @test */
    public function test_migration_history_is_immutable(): void
    {
        /** @var SchemaProcessor $processor */
        $processor  = app(SchemaProcessor::class);
        $definition = $processor->save($this->invoiceSchema([
            ['name' => 'invoice_number', 'type' => 'string'],
        ]));
        app(CompilerPipeline::class)->run($definition, runMigrate: true);

        $files      = $this->migrationFiles();
        $firstFile  = $files[0];
        $firstHash  = md5_file(base_path("database/migrations/{$firstFile}"));
        $firstLogId = BuilderMigrationLog::first()->id;

        $this->compile($this->invoiceSchema([
            ['name' => 'invoice_number', 'type' => 'string'],
            ['name' => 'due_at',         'type' => 'date', 'nullable' => true],
        ], $definition->id));

        $newFiles = $this->migrationFiles();
        $this->assertCount(2, $newFiles);
        $this->assertContains($firstFile, $newFiles, 'Historical migration files must never be deleted or renamed.');
        $this->assertSame(
            $firstHash,
            md5_file(base_path("database/migrations/{$firstFile}")),
            'Historical migration files must never be rewritten.'
        );

        $this->assertSame(2, BuilderMigrationLog::count());
        $this->assertSame(
            BuilderMigrationLog::STATUS_MIGRATED,
            BuilderMigrationLog::find($firstLogId)->status,
            'Historical journal rows are immutable.'
        );
    }

    /** @test */
    public function test_weave_diff_previews_without_compiling(): void
    {
        /** @var SchemaProcessor $processor */
        $processor  = app(SchemaProcessor::class);
        $definition = $processor->save($this->invoiceSchema([
            ['name' => 'invoice_number', 'type' => 'string'],
        ]));
        app(CompilerPipeline::class)->run($definition, runMigrate: true);

        $filesBefore = $this->migrationFiles();

        $uuid = $definition->fields->first()->uuid;
        $processor->save($this->invoiceSchema([
            ['uuid' => $uuid, 'name' => 'invoice_ref', 'type' => 'string'],
        ], $definition->id));

        $this->artisan('weave:diff', ['entity' => 'Invoice'])
            ->expectsOutputToContain('rename_field')
            ->assertExitCode(0);

        $this->assertSame($filesBefore, $this->migrationFiles(), 'weave:diff must not compile or write anything.');

        // Blocked preview: destructive change fails with the reason.
        $processor->save($this->invoiceSchema([
            ['name' => 'other_field', 'type' => 'string'],
        ], $definition->id));
        $this->artisan('weave:diff', ['entity' => 'Invoice'])
            ->expectsOutputToContain('invoice_number')
            ->assertExitCode(1);
    }

    /** @test */
    public function test_diff_service_reports_operations(): void
    {
        /** @var SchemaProcessor $processor */
        $processor  = app(SchemaProcessor::class);
        $definition = $processor->save($this->invoiceSchema([
            ['name' => 'invoice_number', 'type' => 'string'],
        ]));
        app(CompilerPipeline::class)->run($definition, runMigrate: true);

        $uuid = $definition->fields->first()->uuid;
        $next = $processor->save($this->invoiceSchema([
            ['uuid' => $uuid, 'name' => 'invoice_ref', 'type' => 'string'],
            ['name' => 'due_at', 'type' => 'date', 'nullable' => true],
        ], $definition->id));

        /** @var SchemaDiff $diff */
        $diff = app(SchemaDiffService::class)->diffOrFail($next);

        $this->assertTrue($diff->hasChanges());
        $this->assertCount(1, $diff->renamed);
        $this->assertCount(1, $diff->added);
        $this->assertCount(0, $diff->changed);
        $this->assertFalse($diff->isBlocked());
    }
}
