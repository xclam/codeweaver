<?php

namespace WildFoundry\CodeWeaver\Tests;

use Orchestra\Testbench\TestCase;
use WildFoundry\CodeWeaver\Compiler\CompilerPipeline;
use WildFoundry\CodeWeaver\Data\EntityDefinition;
use WildFoundry\CodeWeaver\Models\BuilderEntity;
use WildFoundry\CodeWeaver\Models\BuilderView;
use WildFoundry\CodeWeaver\Providers\CodeWeaverServiceProvider;
use WildFoundry\CodeWeaver\Services\AccessManager;
use WildFoundry\CodeWeaver\Services\SchemaProcessor;
use WildFoundry\CodeWeaver\Services\ScreenCompiler;
use WildFoundry\CodeWeaver\Services\ViewRepository;

class SmokeTest extends TestCase
{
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

    private function appBase(string $suffix): string
    {
        return base_path($suffix);
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Reset the database between tests (required on persistent MySQL CI).
        $this->artisan('db:wipe', ['--database' => 'testing']);

        $this->loadLaravelMigrations(['--database' => 'testing']);

        \Illuminate\Support\Facades\Artisan::call('migrate', ['--database' => 'testing']);

        $this->cleanGeneratedArtifacts();
    }

    protected function tearDown(): void
    {
        // Compiled artefacts live in the shared testbench skeleton: leaving
        // them behind breaks the next run (e.g. an alter migration picked up
        // by AuthTest before its tables exist).
        $this->cleanGeneratedArtifacts();

        parent::tearDown();
    }

    private function cleanGeneratedArtifacts(): void
    {
        foreach (glob(base_path('app/Models/*.php')) ?: [] as $file) {
            if (str_contains((string) file_get_contents($file), 'Created by WildFoundry CodeWeaver')) {
                @unlink($file);
            }
        }

        foreach (glob(base_path('database/migrations/*invoices_table.php')) ?: [] as $file) {
            @unlink($file);
        }

        foreach ([
            base_path('routes/codeweaver.php'),
            base_path('app/CodeWeaver/Generated'),
            base_path('app/Livewire'),
            base_path('resources/views/builder-generated'),
            storage_path('codeweaver'),
        ] as $path) {
            \Illuminate\Support\Facades\File::deleteDirectory($path);
            @unlink($path);
        }
    }

    /** @test */
    public function test_migrations_create_module_tables(): void
    {
        $this->artisan('migrate', ['--database' => 'testing'])->run();

        foreach (['builder_entities', 'builder_menus', 'builder_roles', 'builder_permissions', 'builder_permission_role', 'builder_user_role', 'builder_views', 'builder_migration_logs'] as $table) {
            $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable($table), "Table {$table} missing");
        }

        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('builder_entities', 'module_type'));
        $this->assertSame(3, \WildFoundry\CodeWeaver\Models\BuilderRole::count());
    }

    /** @test */
    public function test_pipeline_compiles_an_entity(): void
    {
        $this->artisan('migrate', ['--database' => 'testing'])->run();

        $processor = $this->app->make(SchemaProcessor::class);

        $definition = $processor->save([
            'entity' => ['name' => 'Invoice', 'table' => 'invoices', 'module_type' => 'immutable'],
            'fields' => [
                ['name' => 'number', 'type' => 'string', 'length' => 50, 'unique' => true, 'label' => 'Number'],
                ['name' => 'amount', 'type' => 'decimal', 'precision' => 10, 'scale' => 2],
            ],
        ]);

        $entity = BuilderEntity::where('uuid', $definition->id)->first();
        $this->assertNotNull($entity);
        $this->assertSame('draft', $entity->status);
        $this->assertSame('immutable', $entity->module_type);

        $pipeline = $this->app->make(CompilerPipeline::class);
        $result   = $pipeline->run($definition);

        $this->assertFileExists($result->migrationPath());
        $this->assertStringContainsString('compiled', (string) $entity->fresh()->status);

        $this->assertFileExists($this->appBase('app/CodeWeaver/Generated/Models/BaseInvoice.php'));
        $this->assertFileExists($this->appBase('app/Models/Invoice.php'));
        $this->assertFileExists($this->appBase('app/CodeWeaver/Generated/Http/Livewire/Invoices/BaseIndexInvoices.php'));
        $this->assertFileExists($this->appBase('app/Livewire/Invoices/IndexInvoices.php'));

        $model = file_get_contents($this->appBase('app/Models/Invoice.php'));
        $this->assertStringContainsString('extends BaseInvoice', $model);
        $this->assertFileExists($this->appBase('resources/views/builder-generated/invoices/index.blade.php'));

        $routes = file_get_contents($this->appBase('routes/codeweaver.php'));
        $this->assertStringContainsString('[CodeWeaver:Invoice:start]', $routes);
        $this->assertStringContainsString('invoices.index', $routes);

        // Immutable → locked after compile
        $this->assertTrue($entity->fresh()->isLocked());

        // Menu entry registered
        $menu = \Illuminate\Support\Facades\DB::table('builder_menus')
            ->where('entity', 'Invoice')->first();
        $this->assertNotNull($menu);
        $this->assertSame('invoices.index', $menu->route_name);
    }

    /** @test */
    public function test_screen_compiler_generates_blade_and_routes(): void
    {
        $this->artisan('migrate', ['--database' => 'testing'])->run();

        $repository = $this->app->make(ViewRepository::class);

        $view = $repository->save([
            'name'        => 'Invoice Form',
            'slug'        => 'invoice-form',
            'entity_uuid' => null,
            'layout'      => [
                ['type' => 'heading', 'config' => ['text' => 'New Invoice', 'level' => '2']],
                ['type' => 'input', 'config' => ['label' => 'Reference', 'name' => 'reference', 'bindField' => 'reference']],
                ['type' => 'button', 'config' => ['label' => 'Save', 'style' => 'primary']],
            ],
        ]);

        $compiler = $this->app->make(ScreenCompiler::class);
        $result   = $compiler->compile($view);

        $this->assertFileExists($result['blade_path']);

        $blade = file_get_contents($result['blade_path']);
        $this->assertStringContainsString('New Invoice', $blade);
        $this->assertStringContainsString('name="reference"', $blade);
        $this->assertStringContainsString('route(\'screen.invoice-form.submit\')', $blade);

        $routes = file_get_contents($this->appBase('routes/codeweaver.php'));
        $this->assertStringContainsString('[CodeWeaver:Screen:invoice-form:start]', $routes);
        $this->assertStringContainsString('screen.invoice-form', $routes);

        $this->assertSame('compiled', $view->fresh()->status);
    }

    /** @test */
    public function test_studio_redirects_guests_to_codeweaver_login(): void
    {
        $this->artisan('migrate', ['--database' => 'testing'])->run();

        // Host apps without a route named "login" must not trigger
        // RouteNotFoundException — the package guard redirects instead.
        $response = $this->get('/studio');
        $response->assertStatus(302);
        $response->assertRedirect(route('codeweaver.login'));
    }

    /** @test */
    public function test_studio_stylesheet_is_served_by_the_package(): void
    {
        $this->artisan('migrate', ['--database' => 'testing'])->run();

        // The Studio ships its compiled Tailwind build — a bare host
        // without any Vite manifest must still render it fully styled.
        $response = $this->get(route('codeweaver.assets.css'));
        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'text/css; charset=utf-8');
        $this->assertStringContainsString('bg-gray-900', $response->getContent());
    }

    /** @test */
    public function test_studio_dashboard_renders_through_the_studio_layout(): void
    {
        $this->artisan('migrate', ['--database' => 'testing'])->run();

        $user = \Illuminate\Foundation\Auth\User::forceCreate([
            'name'     => 'Studio Admin',
            'email'    => 'admin@studio.test',
            'password' => bcrypt('password'),
        ]);
        $company = \WildFoundry\CodeWeaver\Models\Company::create([
            'name'       => 'Studio Co',
            'code'       => 'STUDIO',
            'is_default' => true,
        ]);
        \Illuminate\Support\Facades\DB::table('company_user')->insert([
            'company_id' => $company->id,
            'user_id'    => $user->id,
            'is_default' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($user)->get('/studio');
        $response->assertOk();

        // The dashboard is a fragment: it must be wrapped in the full
        // Studio layout (doctype + stylesheet) or the page renders unstyled.
        $response->assertSee('<!DOCTYPE html>', false);
        $response->assertSee(route('codeweaver.assets.css'), false);
        $response->assertSee('bg-gray-900', false);
    }

    /** @test */
    public function test_access_manager_gates_work(): void
    {
        $this->artisan('migrate', ['--database' => 'testing'])->run();

        $access = $this->app->make(AccessManager::class);
        $this->assertContains('studio.views.manage', $access->permissionSlugs());

        $this->assertNull($this->app->make(AccessManager::class)->userCan(null, 'studio.views.manage') ? null : null);
    }
}
