<?php

namespace WildFoundry\CodeWeaver\Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Orchestra\Testbench\TestCase;
use WildFoundry\CodeWeaver\Compiler\CompilerPipeline;
use WildFoundry\CodeWeaver\Http\Livewire\Studio\Development\EntityEditor;
use WildFoundry\CodeWeaver\Http\Livewire\Studio\Development\EntityList;
use WildFoundry\CodeWeaver\Http\Livewire\Studio\Development\ViewBuilder;
use WildFoundry\CodeWeaver\Http\Livewire\Studio\Development\ViewList;
use WildFoundry\CodeWeaver\Http\Livewire\Studio\Settings\AccountProfile;
use WildFoundry\CodeWeaver\Http\Livewire\Studio\Settings\AccessControl;
use WildFoundry\CodeWeaver\Http\Livewire\Studio\Settings\UserManagement;
use WildFoundry\CodeWeaver\Providers\CodeWeaverServiceProvider;
use WildFoundry\CodeWeaver\Services\SchemaProcessor;
use WildFoundry\CodeWeaver\Services\ViewRepository;

/**
 * Regression: every Studio screen must render. These tests exist because
 * Livewire 4 throws at render time when a blade template references a
 * missing property ($this->availableTypes without #[Computed]) or an
 * undefined variable ($selectedElement() instead of $this->selectedElement()).
 */
class StudioScreensTest extends TestCase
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

        $this->artisan('db:wipe', ['--database' => 'testing']);
        $this->loadLaravelMigrations(['--database' => 'testing']);
        Artisan::call('migrate', ['--database' => 'testing']);

        $model = config('auth.providers.users.model', \App\Models\User::class);
        (new $model())->forceFill([
            'name'     => 'Admin User',
            'email'    => 'screens-admin@example.com',
            'password' => \Illuminate\Support\Facades\Hash::make('secret-password'),
        ])->save();
        $user = $model::where('email', 'screens-admin@example.com')->first();
        app(\WildFoundry\CodeWeaver\Services\AccessManager::class)->assignRole($user, 'admin');
        $this->actingAs($user);
    }

    protected function tearDown(): void
    {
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
            File::deleteDirectory($path);
            @unlink($path);
        }

        parent::tearDown();
    }

    /** @test */
    public function test_development_screens_render(): void
    {
        $this->compileInvoice();

        Livewire::test(EntityList::class)->assertOk();
        Livewire::test(EntityEditor::class)->assertOk();
        Livewire::test(ViewList::class)->assertOk();
        Livewire::test(ViewBuilder::class)->assertOk();
    }

    /** @test */
    public function test_entity_editor_loads_an_existing_entity(): void
    {
        $definition = $this->compileInvoice();

        // The type dropdown that crashed Livewire 4 ($this->availableTypes
        // without #[Computed]) renders inside a field row.
        Livewire::test(EntityEditor::class, ['uuid' => $definition->id])
            ->assertOk()
            ->assertSet('entityName', 'Invoice')
            ->assertSet('fields.0.name', 'invoice_number')
            ->assertSee('String (VARCHAR)')
            ->assertSee('Big integer');
    }

    /** @test */
    public function test_view_builder_loads_an_existing_view(): void
    {
        $view = app(ViewRepository::class)->save([
            'name'        => 'Invoice Form',
            'slug'        => 'invoice-form',
            'entity_uuid' => null,
            'layout'      => [
                ['type' => 'heading', 'config' => ['text' => 'New Invoice', 'level' => '2']],
            ],
        ]);

        Livewire::test(ViewBuilder::class, ['uuid' => $view->uuid])
            ->assertOk()
            ->assertSee('New Invoice', false);
    }

    /** @test */
    public function test_settings_screens_render(): void
    {
        $user = \Illuminate\Foundation\Auth\User::forceCreate([
            'name'     => 'Studio Admin',
            'email'    => 'admin@studio.test',
            'password' => bcrypt('password'),
        ]);

        Livewire::actingAs($user)->test(AccountProfile::class)
            ->assertOk()
            ->assertSet('email', 'admin@studio.test');

        Livewire::actingAs($user)->test(UserManagement::class)->assertOk();
        Livewire::actingAs($user)->test(AccessControl::class)->assertOk();
    }

    private function compileInvoice(): \WildFoundry\CodeWeaver\Data\EntityDefinition
    {
        $processor  = app(SchemaProcessor::class);
        $definition = $processor->save([
            'entity' => ['name' => 'Invoice', 'table' => 'invoices', 'module_type' => 'standard'],
            'fields' => [
                ['name' => 'invoice_number', 'type' => 'string'],
            ],
        ]);

        app(CompilerPipeline::class)->run($definition, runMigrate: true);

        return $definition;
    }
}
