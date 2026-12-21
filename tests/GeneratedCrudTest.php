<?php

namespace WildFoundry\CodeWeaver\Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Orchestra\Testbench\TestCase;
use WildFoundry\CodeWeaver\Compiler\CompilerPipeline;
use WildFoundry\CodeWeaver\Providers\CodeWeaverServiceProvider;
use WildFoundry\CodeWeaver\Services\CompanyContext;
use WildFoundry\CodeWeaver\Services\CsvExportService;
use WildFoundry\CodeWeaver\Services\SchemaProcessor;

/**
 * Lot 1B-a — quality of the generated CRUD (CCT §6.2, §6.5, §10, §2.1):
 * multi-field search, combinable per-type filters, whitelisted multi-column
 * sort, pagination, column visibility, bulk actions, CSV export,
 * typed create/edit forms, tenant isolation and legacy tenant upgrade.
 */
class GeneratedCrudTest extends TestCase
{
    private $companyA;

    private $companyB;

    protected function getPackageProviders($app): array
    {
        return [
            \Livewire\LivewireServiceProvider::class,
            \BladeUI\Icons\BladeIconsServiceProvider::class,
            \BladeUI\Heroicons\BladeHeroiconsServiceProvider::class,
            CodeWeaverServiceProvider::class,
        ];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('app.key', 'base64:2fl+Ktvkfl+Fuz4Qp/A75G2RTiWVA/ZoKZvp6fiiM10=');

        // CI can switch the "testing" connection to MySQL 8 (DECISIONS.md #7).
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

        $this->companyA = \WildFoundry\CodeWeaver\Models\Company::create(['name' => 'Company A', 'code' => 'CA']);
        $this->companyB = \WildFoundry\CodeWeaver\Models\Company::create(['name' => 'Company B', 'code' => 'CB', 'is_default' => true]);

        $this->actingAs($this->createAdminUser());

        $this->compile();

        $this->loadGeneratedClasses();
        $this->loadGeneratedRoutes();
    }

    private function createAdminUser(): object
    {
        $model = config('auth.providers.users.model', \App\Models\User::class);

        (new $model())->forceFill([
            'name'     => 'Admin User',
            'email'    => 'crud-admin@example.com',
            'password' => \Illuminate\Support\Facades\Hash::make('secret-password'),
        ])->save();

        $user = $model::where('email', 'crud-admin@example.com')->first();
        app(\WildFoundry\CodeWeaver\Services\AccessManager::class)->assignRole($user, 'admin');

        return $user;
    }

    protected function tearDown(): void
    {
        $this->cleanGeneratedArtifacts();

        parent::tearDown();
    }

    // ── Generated structure ──────────────────────────────────────────────────

    /** @test */
    public function test_generated_migration_carries_company_id_and_base_model_is_tenant_aware(): void
    {
        $migrations = glob(database_path('migrations/*create_tickets_table.php'));

        $this->assertNotEmpty($migrations, 'The CREATE migration must exist.');
        $migration = file_get_contents($migrations[0]);
        $this->assertStringContainsString("unsignedBigInteger('company_id')->nullable()", $migration);
        $this->assertStringContainsString("\$table->index('company_id')", $migration);

        $baseModel = file_get_contents(base_path('app/CodeWeaver/Generated/Models/BaseTicket.php'));
        $this->assertStringContainsString('use BelongsToCompany;', $baseModel);

        $this->assertTrue(Schema::hasColumn('tickets', 'company_id'));
    }

    /** @test */
    public function test_generated_index_class_is_a_base_class_and_child_extends_it(): void
    {
        $base = file_get_contents(base_path('app/CodeWeaver/Generated/Http/Livewire/Tickets/BaseIndexTickets.php'));
        $child = file_get_contents(base_path('app/Livewire/Tickets/IndexTickets.php'));

        $this->assertStringContainsString('class BaseIndexTickets extends Component', $base);
        $this->assertStringContainsString('class IndexTickets extends BaseIndexTickets', $child);
        $this->assertStringContainsString('public array $filterable', $base);
        $this->assertStringContainsString("'field' => 'status', 'type' => 'enum'", $base);
    }

    /** @test */
    public function test_generated_form_views_render_inputs_by_type(): void
    {
        $create = file_get_contents(base_path('resources/views/builder-generated/tickets/create.blade.php'));

        $this->assertStringContainsString('type="number"', $create, 'Decimal fields render a number input.');
        $this->assertStringContainsString('type="date"', $create, 'Date fields render a date input.');
        $this->assertStringContainsString('<textarea', $create, 'Text fields render a textarea.');
        $this->assertStringContainsString('type="checkbox"', $create, 'Boolean fields render a checkbox.');
        $this->assertStringContainsString('<option value="draft">draft</option>', $create, 'Enum fields render their options.');
        $this->assertStringContainsString('type="url"', $create, 'URL fields render a url input.');

        $index = file_get_contents(base_path('resources/views/builder-generated/tickets/index.blade.php'));
        $this->assertStringContainsString('wire:click="sortBy(\'status\')"', $index, 'Headers are sortable.');
        $this->assertStringContainsString('wire:model.live="filters.status"', $index, 'Enum filters render a select.');
        $this->assertStringContainsString('filters.total.min', $index, 'Numeric filters render a range.');
    }

    // ── Index behaviors ──────────────────────────────────────────────────────

    /** @test */
    public function test_index_searches_across_all_searchable_fields(): void
    {
        $alpha = $this->createTicket(['reference' => 'TKT-001', 'customer' => 'Alpha Corp', 'total' => 50]);
        $beta  = $this->createTicket(['reference' => 'X-42', 'customer' => 'Beta LLC', 'total' => 150]);

        $this->asCompany($this->companyB->id, fn () => Livewire::test(\App\Livewire\Tickets\IndexTickets::class)
            ->set('search', 'Beta')
            ->assertViewHas('items', fn ($items) => $items->getCollection()->contains('id', $beta->id)
                && ! $items->getCollection()->contains('id', $alpha->id)));

        $this->asCompany($this->companyB->id, fn () => Livewire::test(\App\Livewire\Tickets\IndexTickets::class)
            ->set('search', 'TKT-001')
            ->assertViewHas('items', fn ($items) => $items->getCollection()->contains('id', $alpha->id)));
    }

    /** @test */
    public function test_index_filters_are_combinable_by_type(): void
    {
        $draft = $this->createTicket(['reference' => 'TKT-D', 'customer' => 'A', 'total' => 50, 'status' => 'draft']);
        $paid  = $this->createTicket(['reference' => 'TKT-P', 'customer' => 'B', 'total' => 150, 'status' => 'paid']);
        $big   = $this->createTicket(['reference' => 'TKT-B', 'customer' => 'C', 'total' => 500, 'status' => 'paid']);

        $component = $this->asCompany($this->companyB->id, fn () => Livewire::test(\App\Livewire\Tickets\IndexTickets::class)
            ->set('filters.status', 'paid')
            ->assertViewHas('items', fn ($items) => $items->getCollection()->pluck('id')->sort()->values()->all()
                === collect([$paid->id, $big->id])->sort()->values()->all()));

        // Combined: enum + numeric range.
        $this->asCompany($this->companyB->id, fn () => $component
            ->set('filters.total.min', 100)
            ->set('filters.total.max', 200)
            ->assertViewHas('items', fn ($items) => $items->getCollection()->pluck('id')->all() === [$paid->id]));

        // Boolean filter.
        $this->asCompany($this->companyB->id, fn () => \App\Models\Ticket::query()->whereIn('id', [$draft->id, $big->id])->update(['is_paid' => true]));

        $this->asCompany($this->companyB->id, fn () => Livewire::test(\App\Livewire\Tickets\IndexTickets::class)
            ->set('filters.is_paid', '1')
            ->assertViewHas('items', fn ($items) => $items->getCollection()->count() === 2));
    }

    /** @test */
    public function test_index_sort_is_whitelisted_and_togglable(): void
    {
        $this->createTicket(['reference' => 'TKT-1', 'customer' => 'A', 'total' => 300]);
        $this->createTicket(['reference' => 'TKT-2', 'customer' => 'B', 'total' => 100]);
        $this->createTicket(['reference' => 'TKT-3', 'customer' => 'C', 'total' => 200]);

        $component = $this->asCompany($this->companyB->id, fn () => Livewire::test(\App\Livewire\Tickets\IndexTickets::class));

        $this->asCompany($this->companyB->id, fn () => $component
            ->call('sortBy', 'total')
            ->assertViewHas('items', fn ($items) => $items->getCollection()->pluck('total')->all()
                === ['100.00', '200.00', '300.00']));

        $this->asCompany($this->companyB->id, fn () => $component
            ->call('sortBy', 'total')
            ->assertViewHas('items', fn ($items) => $items->getCollection()->pluck('total')->all()
                === ['300.00', '200.00', '100.00']));

        // A non-whitelisted field must not be applied.
        $this->asCompany($this->companyB->id, fn () => $component
            ->set('sortField', 'reference')
            ->call('sortBy', 'evil_column; --')
            ->assertViewHas('items', fn ($items) => $items->getCollection()->pluck('total')->all()
                === ['200.00', '100.00', '300.00']));
    }

    /** @test */
    public function test_index_pagination_respects_per_page(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $this->createTicket(['reference' => "TKT-{$i}", 'customer' => "C{$i}", 'total' => $i * 10]);
        }

        $this->asCompany($this->companyB->id, fn () => Livewire::withQueryParams(['page' => 1])
            ->test(\App\Livewire\Tickets\IndexTickets::class)
            ->set('perPage', 2)
            ->assertViewHas('items', fn ($items) => $items->count() === 2 && $items->total() === 3));
    }

    /** @test */
    public function test_column_visibility_is_session_persisted_and_last_column_guarded(): void
    {
        $component = $this->asCompany($this->companyB->id, fn () => Livewire::test(\App\Livewire\Tickets\IndexTickets::class));

        $this->assertContains('total', $component->instance()->visibleColumns());

        $this->asCompany($this->companyB->id, fn () => $component->call('toggleColumn', 'total'));
        $this->assertNotContains('total', session('codeweaver.columns.tickets'));
        $this->assertNotContains('total', $component->instance()->visibleColumns());

        // Re-show, then guard: the last remaining column cannot be hidden.
        $this->asCompany($this->companyB->id, fn () => $component->call('toggleColumn', 'total'));

        $columns = session('codeweaver.columns.tickets', []);
        foreach (array_diff(['reference', 'customer', 'status', 'total', 'is_paid', 'due_date', 'notes', 'website'], ['notes']) as $field) {
            if (in_array($field, $columns)) {
                $this->asCompany($this->companyB->id, fn () => $component->call('toggleColumn', $field));
            }
        }
        $remaining = $component->instance()->visibleColumns();
        $this->assertCount(1, $remaining);

        $this->asCompany($this->companyB->id, fn () => $component->call('toggleColumn', $remaining[0]));
        $this->assertContains($remaining[0], $component->instance()->visibleColumns(), 'The last visible column cannot be hidden.');
    }

    /** @test */
    public function test_bulk_delete_removes_only_selected_rows(): void
    {
        $first  = $this->createTicket(['reference' => 'TKT-1', 'customer' => 'A', 'total' => 10]);
        $second = $this->createTicket(['reference' => 'TKT-2', 'customer' => 'B', 'total' => 20]);
        $third  = $this->createTicket(['reference' => 'TKT-3', 'customer' => 'C', 'total' => 30]);

        $this->asCompany($this->companyB->id, fn () => Livewire::test(\App\Livewire\Tickets\IndexTickets::class)
            ->set('selected', [(string) $first->id, (string) $third->id])
            ->call('deleteSelected'));

        $this->assertDatabaseMissing('tickets', ['id' => $first->id]);
        $this->assertDatabaseMissing('tickets', ['id' => $third->id]);
        $this->assertDatabaseHas('tickets', ['id' => $second->id]);
    }

    // ── CSV export (CCT §10) ─────────────────────────────────────────────────

    /** @test */
    public function test_csv_export_adds_bom_and_neutralizes_formulas(): void
    {
        $service = app(CsvExportService::class);
        $rows = [
            (object) ['customer' => '=HYPERLINK("http://evil")', 'total' => '100.00'],
            (object) ['customer' => '+cmd|/C calc', 'total' => '50.50'],
            (object) ['customer' => '+33612345678', 'total' => '-12.5'],
        ];

        $csv = $service->toCsv($rows, ['customer' => 'Customer', 'total' => 'Total']);

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv, 'The file starts with a UTF-8 BOM.');
        $this->assertStringContainsString("'=HYPERLINK", $csv, 'Formula-like cells are neutralized.');
        $this->assertStringContainsString("'+cmd", $csv);
        $this->assertStringContainsString("'+33612345678", $csv);
        $this->assertStringContainsString('"-12.5"', $csv, 'Typed numeric values are not altered.');

        $semicolon = $service->toCsv($rows, ['customer' => 'Customer', 'total' => 'Total'], ';');
        $this->assertStringContainsString('"-12.5"', $semicolon);
        $this->assertStringContainsString(';', explode("\r\n", $semicolon)[0]);
    }

    /** @test */
    public function test_csv_stream_is_capped_at_1000_rows(): void
    {
        for ($i = 1; $i <= 1005; $i++) {
            DB::table('tickets')->insert([
                'reference' => "TKT-{$i}",
                'customer'       => "C{$i}",
                'total'          => $i,
                'company_id'     => $this->companyB->id,
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);
        }

        $this->asCompany($this->companyB->id, function () {
            ob_start();
            try {
                app(CsvExportService::class)
                    ->streamDownload(\App\Models\Ticket::query()->orderBy('id'), 'tickets.csv', ['reference' => 'Number'])
                    ->sendContent();
                $content = ob_get_clean();
            } catch (\Throwable $e) {
                ob_end_clean();
                throw $e;
            }

            $lines = array_values(array_filter(explode("\r\n", $content)));
            $this->assertCount(1001, $lines, 'Header + at most 1000 data rows (CCT §10).');
        });
    }

    // ── Create / Edit forms ──────────────────────────────────────────────────

    /** @test */
    public function test_create_form_validates_by_type_and_persists_with_context_company(): void
    {
        $this->asCompany($this->companyB->id, fn () => Livewire::test(\App\Livewire\Tickets\CreateTicket::class)
            ->set('reference', '')
            ->set('total', 100)
            ->set('status', 'bogus-value')
            ->call('save')
            ->assertHasErrors(['reference', 'status']));

        $this->asCompany($this->companyB->id, fn () => Livewire::test(\App\Livewire\Tickets\CreateTicket::class)
            ->set('reference', 'TKT-OK')
            ->set('customer', 'Acme')
            ->set('total', '199.99')
            ->set('status', 'sent')
            ->set('due_date', '2026-03-01')
            ->set('website', 'https://example.com')
            ->call('save')
            ->assertHasNoErrors());

        $this->assertDatabaseHas('tickets', [
            'reference' => 'TKT-OK',
            'status'         => 'sent',
            'company_id'     => $this->companyB->id,
        ]);
    }

    /** @test */
    public function test_edit_form_fills_typed_values_and_updates(): void
    {
        $record = $this->createTicket([
            'reference' => 'TKT-EDIT',
            'customer'       => 'Acme',
            'total'          => 150,
            'status'         => 'draft',
            'due_date'       => '2026-05-01',
            'is_paid'        => false,
        ]);

        $component = $this->asCompany(
            $this->companyB->id,
            fn () => Livewire::test(\App\Livewire\Tickets\EditTicket::class, ['record' => $record]),
        );

        $component->assertSet('reference', 'TKT-EDIT')
            ->assertSet('total', '150.00')
            ->assertSet('due_date', '2026-05-01');

        $this->asCompany($this->companyB->id, fn () => $component
            ->set('total', '250.75')
            ->set('status', 'paid')
            ->call('save')
            ->assertHasNoErrors());

        $this->assertDatabaseHas('tickets', [
            'id'     => $record->id,
            'total'  => '250.75',
            'status' => 'paid',
        ]);
    }

    // ── Tenant isolation through the generated CRUD (CCT §2.1) ───────────────

    /** @test */
    public function test_generated_crud_is_isolated_per_company(): void
    {
        $ours = $this->createTicket(['reference' => 'TKT-B1', 'customer' => 'B customer', 'total' => 10]);
        $this->asCompany($this->companyA->id, fn () => \App\Models\Ticket::create([
            'reference' => 'TKT-A1',
            'customer'       => 'A customer',
            'total'          => 20,
        ]));

        $this->asCompany($this->companyB->id, fn () => Livewire::test(\App\Livewire\Tickets\IndexTickets::class)
            ->assertViewHas('items', fn ($items) => $items->getCollection()->pluck('id')->all() === [$ours->id]
                && $items->getCollection()->first()->company_id === $this->companyB->id));

        // A create through the component stamps the active context company —
        // a client-supplied company_id is never trusted (CCT §2.3).
        $other = $this->asCompany($this->companyA->id, fn () => \App\Models\Ticket::create([
            'reference' => 'TKT-A2',
            'customer'       => 'X',
            'total'          => 5,
            'company_id'     => $this->companyB->id,
        ]));

        $this->assertSame($this->companyA->id, $other->company_id);
    }

    // ── Legacy tenant upgrade ────────────────────────────────────────────────

    /** @test */
    public function test_weave_tenant_upgrade_adds_company_id_and_backfills_default_company(): void
    {
        Schema::table('tickets', function ($table) {
            $table->dropIndex(['company_id']);
            $table->dropColumn('company_id');
        });

        DB::table('tickets')->insert([
            'reference' => 'LEGACY-1',
            'customer'       => 'Old row',
            'total'          => 1,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        $this->artisan('weave:tenant-upgrade', ['entity' => 'Ticket'])->assertSuccessful();

        $this->assertTrue(Schema::hasColumn('tickets', 'company_id'));

        $row = DB::table('tickets')->where('reference', 'LEGACY-1')->first();
        $this->assertSame($this->companyB->id, $row->company_id, 'Existing rows are backfilled with the default company.');

        // Idempotent second run.
        $this->artisan('weave:tenant-upgrade', ['entity' => 'Ticket'])->assertSuccessful();
        $this->assertSame(1, DB::table('tickets')->count());
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function asCompany(int $companyId, callable $callback): mixed
    {
        return app(CompanyContext::class)->runFor($companyId, $callback);
    }

    private function createTicket(array $attributes): \App\Models\Ticket
    {
        $defaults = ['customer' => 'Acme', 'total' => 100];
        $attributes += $defaults;

        return $this->asCompany($this->companyB->id, fn () => \App\Models\Ticket::create($attributes));
    }

    private function compile(): void
    {
        $processor = app(SchemaProcessor::class);
        $definition = $processor->save($this->ticketSchema());

        app(CompilerPipeline::class)->run($definition, runMigrate: true);
    }

    private function loadGeneratedClasses(): void
    {
        $pairs = [
            [base_path('app/CodeWeaver/Generated/Models/BaseTicket.php'), \App\CodeWeaver\Generated\Models\BaseTicket::class],
            [base_path('app/Models/Ticket.php'), \App\Models\Ticket::class],
            [base_path('app/CodeWeaver/Generated/Http/Livewire/Tickets/BaseIndexTickets.php'), \App\CodeWeaver\Generated\Http\Livewire\Tickets\BaseIndexTickets::class],
            [base_path('app/Livewire/Tickets/IndexTickets.php'), \App\Livewire\Tickets\IndexTickets::class],
            [base_path('app/CodeWeaver/Generated/Http/Livewire/Tickets/BaseCreateTicket.php'), \App\CodeWeaver\Generated\Http\Livewire\Tickets\BaseCreateTicket::class],
            [base_path('app/Livewire/Tickets/CreateTicket.php'), \App\Livewire\Tickets\CreateTicket::class],
            [base_path('app/CodeWeaver/Generated/Http/Livewire/Tickets/BaseEditTicket.php'), \App\CodeWeaver\Generated\Http\Livewire\Tickets\BaseEditTicket::class],
            [base_path('app/Livewire/Tickets/EditTicket.php'), \App\Livewire\Tickets\EditTicket::class],
        ];

        foreach ($pairs as [$path, $class]) {
            if (! class_exists($class)) {
                require $path;
            }
        }
    }

    /** The host includes routes/codeweaver.php via web.php (weave:init). */
    private function loadGeneratedRoutes(): void
    {
        if (! Route::has('tickets.index')) {
            require base_path('routes/codeweaver.php');
        }
    }

    private function ticketSchema(): array
    {
        return [
            'entity' => ['name' => 'Ticket', 'table' => 'tickets', 'module_type' => 'standard'],
            'fields' => [
                ['name' => 'reference', 'type' => 'string', 'searchable' => true, 'label' => 'Ticket number'],
                ['name' => 'customer',       'type' => 'string', 'searchable' => true, 'label' => 'Customer'],
                ['name' => 'status',         'type' => 'enum', 'values' => ['draft', 'sent', 'paid'], 'nullable' => true, 'label' => 'Status'],
                ['name' => 'total',          'type' => 'decimal', 'precision' => 10, 'scale' => 2, 'label' => 'Total'],
                ['name' => 'is_paid',        'type' => 'boolean', 'nullable' => true, 'label' => 'Paid'],
                ['name' => 'due_date',       'type' => 'date', 'nullable' => true, 'label' => 'Due date'],
                ['name' => 'notes',          'type' => 'text', 'nullable' => true, 'label' => 'Notes'],
                ['name' => 'website',        'type' => 'url', 'nullable' => true, 'label' => 'Website'],
            ],
        ];
    }

    private function cleanGeneratedArtifacts(): void
    {
        foreach (glob(base_path('database/migrations/*tickets_table.php')) ?: [] as $file) {
            @unlink($file);
        }

        foreach (glob(base_path('app/Models/*.php')) ?: [] as $file) {
            if (str_contains((string) file_get_contents($file), 'Created by WildFoundry CodeWeaver')) {
                @unlink($file);
            }
        }

        foreach (glob(base_path('app/Livewire/Tickets/*.php')) ?: [] as $file) {
            if (str_contains((string) file_get_contents($file), 'Created by WildFoundry CodeWeaver')) {
                @unlink($file);
            }
        }

        foreach ([
            base_path('routes/codeweaver.php'),
            base_path('app/CodeWeaver/Generated'),
            base_path('app/Livewire/Tickets'),
            base_path('resources/views/builder-generated'),
        ] as $path) {
            if (is_dir($path)) {
                File::deleteDirectory($path);
            } else {
                @unlink($path);
            }
        }
    }
}
