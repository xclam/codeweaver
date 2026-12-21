<?php

namespace WildFoundry\CodeWeaver\Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Orchestra\Testbench\TestCase;
use WildFoundry\CodeWeaver\Compiler\CompilerPipeline;
use WildFoundry\CodeWeaver\Http\Livewire\Studio\Development\EntityEditor;
use WildFoundry\CodeWeaver\Models\BuilderEntity;
use WildFoundry\CodeWeaver\Providers\CodeWeaverServiceProvider;
use WildFoundry\CodeWeaver\Services\SchemaProcessor;

/**
 * Entity editor save/compile flows. The validation-visibility test is a
 * regression for a silent save: the blade looked the entityName error up
 * under '@error(name)' and validation failures were displayed nowhere,
 * so a blocked save looked like "the button loads but nothing happens".
 */
class EntityEditorTest extends TestCase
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

        $this->actingAs($this->createAdminUser());
    }

    private function createAdminUser(): object
    {
        $model = config('auth.providers.users.model', \App\Models\User::class);

        (new $model())->forceFill([
            'name'     => 'Admin User',
            'email'    => 'editor-admin@example.com',
            'password' => \Illuminate\Support\Facades\Hash::make('secret-password'),
        ])->save();

        $user = $model::where('email', 'editor-admin@example.com')->first();
        app(\WildFoundry\CodeWeaver\Services\AccessManager::class)->assignRole($user, 'admin');

        return $user;
    }

    protected function tearDown(): void
    {
        foreach (glob(base_path('database/migrations/*_table.php')) ?: [] as $file) {
            foreach (['editor_notes', 'editor_tasks', 'customers', 'tickets', 'invoices', 'clients', 'eleves'] as $table) {
                if (str_contains(basename($file), $table)) {
                    @unlink($file);
                }
            }
        }

        File::deleteDirectory(base_path('app/CodeWeaver'));
        File::deleteDirectory(base_path('app/Models'));
        File::deleteDirectory(base_path('app/Livewire'));
        File::deleteDirectory(base_path('resources/views/builder-generated'));
        @unlink(base_path('routes/codeweaver.php'));

        parent::tearDown();
    }

    /** @test */
    public function test_entity_editor_saves_and_compiles_a_new_entity(): void
    {
        $component = Livewire::test(EntityEditor::class)
            ->set('entityName', 'EditorNote')
            ->set('tableName', 'editor_notes')
            ->set('fields', [[
                'name'       => 'full_name',
                'type'       => 'string',
                'nullable'   => false,
                'unique'     => false,
                'searchable' => true,
                'label'      => 'Full name',
            ]]);

        $component->call('saveSchema')->assertHasNoErrors();

        $component->call('validateEntity')->assertHasNoErrors();

        $this->assertNull($component->get('compilationError'));
        $this->assertNotNull($component->get('compilationResult'));

        $entity = BuilderEntity::query()->where('name', 'EditorNote')->first();
        $this->assertNotNull($entity, 'The saved schema must appear in the entity registry.');
        $this->assertSame(BuilderEntity::STATUS_COMPILED, $entity->status);
    }

    /** @test */
    public function test_validation_errors_are_displayed_and_not_silent(): void
    {
        $component = Livewire::test(EntityEditor::class)
            ->set('entityName', '9lives')
            ->set('fields', [[
                'name'       => 'full_name',
                'type'       => 'string',
                'nullable'   => false,
                'unique'     => false,
                'searchable' => false,
                'label'      => 'Full name',
            ]]);

        $component->call('saveSchema')
            ->assertHasErrors('entityName')
            ->assertSee('PascalCase', 'The blocked save must be visible to the user.');

        $this->assertSame(0, BuilderEntity::count(), 'A blocked save must not persist anything.');
    }

    /** @test */
    public function test_names_are_auto_sanitized_on_save(): void
    {
        $component = Livewire::test(EntityEditor::class)
            ->set('entityName', 'clients')
            ->set('fields', [[
                'name'       => 'Nom Complet',
                'type'       => 'string',
                'nullable'   => false,
                'unique'     => false,
                'searchable' => true,
                'label'      => 'Full name',
            ]]);

        $component->call('saveSchema')->assertHasNoErrors();

        $instance = $component->instance();
        $this->assertSame('Clients', $instance->entityName);
        $this->assertSame('clients', $instance->tableName);
        $this->assertSame('nom_complet', $instance->fields[0]['name']);

        $entity = BuilderEntity::query()->where('name', 'Clients')->first();
        $this->assertNotNull($entity, 'The sanitized entity must appear in the registry.');
    }

    /** @test */
    public function test_accented_names_are_sanitized(): void
    {
        $component = Livewire::test(EntityEditor::class)
            ->set('entityName', 'élèves')
            ->set('fields', [[
                'name'       => 'Niveau Scolaire',
                'type'       => 'string',
                'nullable'   => false,
                'unique'     => false,
                'searchable' => false,
                'label'      => 'Level',
            ]]);

        $component->call('saveSchema')->assertHasNoErrors();

        $instance = $component->instance();
        $this->assertSame('Eleves', $instance->entityName);
        $this->assertSame('eleves', $instance->tableName);
        $this->assertSame('niveau_scolaire', $instance->fields[0]['name']);
    }

    /** @test */
    public function test_existing_entity_recompiles_without_changes(): void
    {
        $processor  = app(SchemaProcessor::class);
        $definition = $processor->save([
            'entity' => ['name' => 'EditorTask', 'table' => 'editor_tasks', 'module_type' => 'standard'],
            'fields' => [['name' => 'title', 'type' => 'string']],
        ]);
        app(CompilerPipeline::class)->run($definition, runMigrate: true);

        $component = Livewire::test(EntityEditor::class, ['uuid' => $definition->id]);
        $component->call('validateEntity')->assertHasNoErrors();

        $this->assertNull($component->get('compilationError'));
        $this->assertSame(BuilderEntity::STATUS_COMPILED, $entity = $definition = BuilderEntity::where('uuid', $definition->id)->first()->status);
    }
}
