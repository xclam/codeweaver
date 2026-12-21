<?php

namespace WildFoundry\CodeWeaver\Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Orchestra\Testbench\TestCase;
use WildFoundry\CodeWeaver\Models\Company;
use WildFoundry\CodeWeaver\Providers\CodeWeaverServiceProvider;
use WildFoundry\CodeWeaver\Services\AccessManager;
use WildFoundry\CodeWeaver\Services\AuthorizationService;
use WildFoundry\CodeWeaver\Services\CompanyContext;
use WildFoundry\CodeWeaver\Services\SchemaProcessor;

/**
 * Lot C-1 (CCT §4.2): AuthorizationService semantics — default deny,
 * explicit individual deny first, individual derogation over role denials,
 * role deny over role allows, most-restrictive record scope — system roles
 * (§4.1, no implicit cross-data access) and server-side enforcement in the
 * generated CRUD (permission + record scope + created_by ownership).
 */
class LotC1AccessTest extends TestCase
{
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

        Company::create(['name' => 'Company A', 'code' => 'CA']);
        $this->companyB = Company::create(['name' => 'Company B', 'code' => 'CB', 'is_default' => true]);
    }

    protected function tearDown(): void
    {
        foreach (glob(base_path('database/migrations/*notes_table.php')) ?: [] as $file) {
            @unlink($file);
        }

        File::deleteDirectory(base_path('app/CodeWeaver'));
        File::deleteDirectory(base_path('app/Models'));
        File::deleteDirectory(base_path('app/Livewire'));
        File::deleteDirectory(base_path('resources/views/builder-generated'));
        @unlink(base_path('routes/codeweaver.php'));

        parent::tearDown();
    }

    private function user(string $email = 'user@example.com'): object
    {
        $model = config('auth.providers.users.model', \App\Models\User::class);

        (new $model())->forceFill([
            'name'     => 'Test User',
            'email'    => $email,
            'password' => \Illuminate\Support\Facades\Hash::make('secret-password'),
        ])->save();

        return $model::where('email', $email)->first();
    }

    private function authorizer(): AuthorizationService
    {
        return app(AuthorizationService::class);
    }

    // ── §4.2 semantics ───────────────────────────────────────────────────────

    /** @test */
    public function test_access_is_denied_by_default(): void
    {
        $user = $this->user();

        $this->assertFalse($this->authorizer()->can($user, 'crud.view'));
        $this->assertFalse($this->authorizer()->can(null, 'crud.view'));
    }

    /** @test */
    public function test_a_role_allow_grants_access(): void
    {
        $user = $this->user();
        app(AccessManager::class)->assignRole($user, 'company_admin');

        $this->assertTrue($this->authorizer()->can($user, 'crud.view'));
    }

    /** @test */
    public function test_a_role_deny_beats_every_role_allow(): void
    {
        $user = $this->user();
        app(AccessManager::class)->assignRole($user, 'company_admin');
        app(AccessManager::class)->assignRole($user, 'super_admin');

        $denyRole = \WildFoundry\CodeWeaver\Models\BuilderRole::where('slug', 'viewer')->first();
        $permission = \WildFoundry\CodeWeaver\Models\BuilderPermission::where('slug', 'crud.view')->first();
        \Illuminate\Support\Facades\DB::table('builder_permission_role')->updateOrInsert(
            ['role_id' => $denyRole->id, 'permission_id' => $permission->id],
            ['effect' => 'deny']
        );
        app(AccessManager::class)->assignRole($user, 'viewer');

        $this->assertFalse($this->authorizer()->can($user, 'crud.view'));
    }

    /** @test */
    public function test_an_individual_allow_overrides_a_role_deny(): void
    {
        $user = $this->user();
        app(AccessManager::class)->assignRole($user, 'viewer');

        $denyRole = \WildFoundry\CodeWeaver\Models\BuilderRole::where('slug', 'viewer')->first();
        $permission = \WildFoundry\CodeWeaver\Models\BuilderPermission::where('slug', 'crud.view')->first();
        \Illuminate\Support\Facades\DB::table('builder_permission_role')->updateOrInsert(
            ['role_id' => $denyRole->id, 'permission_id' => $permission->id],
            ['effect' => 'deny']
        );

        $this->assertFalse($this->authorizer()->can($user, 'crud.view'));

        app(AccessManager::class)->grant($user, 'crud.view', 'allow', 'company');

        $this->assertTrue($this->authorizer()->can($user, 'crud.view'));
        $this->assertSame('company', $this->authorizer()->recordScope($user, 'crud.view'));
    }

    /** @test */
    public function test_an_individual_deny_is_final(): void
    {
        $user = $this->user();
        app(AccessManager::class)->assignRole($user, 'super_admin');

        $this->assertTrue($this->authorizer()->can($user, 'crud.view'));

        app(AccessManager::class)->grant($user, 'crud.view', 'deny');

        $this->assertFalse($this->authorizer()->can($user, 'crud.view'));
    }

    /** @test */
    public function test_the_record_scope_is_the_most_restrictive_across_roles(): void
    {
        $user = $this->user();
        app(AccessManager::class)->assignRole($user, 'super_admin');
        app(AccessManager::class)->assignRole($user, 'company_admin');

        $this->assertSame('company', $this->authorizer()->recordScope($user, 'crud.view'));

        $ownRole = \WildFoundry\CodeWeaver\Models\BuilderRole::create(['slug' => 'own-only', 'label' => 'Own only']);
        $permission = \WildFoundry\CodeWeaver\Models\BuilderPermission::where('slug', 'crud.view')->first();
        \Illuminate\Support\Facades\DB::table('builder_permission_role')->updateOrInsert(
            ['role_id' => $ownRole->id, 'permission_id' => $permission->id],
            ['effect' => 'allow', 'record_scope' => 'own']
        );
        app(AccessManager::class)->assignRole($user, 'own-only');

        $this->assertSame('own', $this->authorizer()->recordScope($user, 'crud.view'));
    }

    // ── §4.1 system roles ────────────────────────────────────────────────────

    /** @test */
    public function test_platform_admin_has_no_implicit_business_data_access(): void
    {
        $user = $this->user();
        app(AccessManager::class)->assignRole($user, 'platform_admin');

        $this->assertTrue($this->authorizer()->can($user, 'studio.entities.manage'));
        $this->assertTrue($this->authorizer()->can($user, 'studio.users.manage'));
        $this->assertFalse($this->authorizer()->can($user, 'crud.view'));
        $this->assertFalse($this->authorizer()->can($user, 'crud.delete'));
    }

    /** @test */
    public function test_company_admin_crud_is_company_scoped(): void
    {
        $user = $this->user();
        app(AccessManager::class)->assignRole($user, 'company_admin');

        $this->assertTrue($this->authorizer()->can($user, 'crud.view'));
        $this->assertTrue($this->authorizer()->can($user, 'export_csv'));
        $this->assertSame('company', $this->authorizer()->recordScope($user, 'crud.view'));
        $this->assertFalse($this->authorizer()->can($user, 'compile'));
        $this->assertFalse($this->authorizer()->can($user, 'studio.users.manage'));
    }

    /** @test */
    public function test_legacy_admin_role_keeps_full_access_without_a_bypass(): void
    {
        $user = $this->user();
        app(AccessManager::class)->assignRole($user, AccessManager::ADMIN_ROLE);

        foreach (['crud.view', 'crud.create', 'crud.edit', 'crud.delete', 'compile', 'export_csv', 'studio.users.manage'] as $slug) {
            $this->assertTrue($this->authorizer()->can($user, $slug), "Legacy admin must keep {$slug} explicitly.");
        }

        $this->assertFalse($this->authorizer()->can($this->user('other@example.com'), 'crud.view'));
    }

    // ── Generated CRUD enforcement ───────────────────────────────────────────

    private function loadGeneratedClasses(): void
    {
        $pairs = [
            [base_path('app/CodeWeaver/Generated/Models/BaseNote.php'), \App\CodeWeaver\Generated\Models\BaseNote::class],
            [base_path('app/Models/Note.php'), \App\Models\Note::class],
            [base_path('app/CodeWeaver/Generated/Http/Livewire/Notes/BaseIndexNotes.php'), \App\CodeWeaver\Generated\Http\Livewire\Notes\BaseIndexNotes::class],
            [base_path('app/Livewire/Notes/IndexNotes.php'), \App\Livewire\Notes\IndexNotes::class],
            [base_path('app/CodeWeaver/Generated/Http/Livewire/Notes/BaseCreateNote.php'), \App\CodeWeaver\Generated\Http\Livewire\Notes\BaseCreateNote::class],
            [base_path('app/Livewire/Notes/CreateNote.php'), \App\Livewire\Notes\CreateNote::class],
            [base_path('app/CodeWeaver/Generated/Http/Livewire/Notes/BaseEditNote.php'), \App\CodeWeaver\Generated\Http\Livewire\Notes\BaseEditNote::class],
            [base_path('app/Livewire/Notes/EditNote.php'), \App\Livewire\Notes\EditNote::class],
        ];

        foreach ($pairs as [$path, $class]) {
            if (! class_exists($class)) {
                require $path;
            }
        }
    }

    private function compileNotes(): void
    {
        $processor = app(SchemaProcessor::class);
        $definition = $processor->save([
            'entity' => ['name' => 'Note', 'table' => 'notes', 'module_type' => 'standard'],
            'fields' => [
                ['name' => 'title', 'type' => 'string'],
                ['name' => 'body', 'type' => 'text', 'nullable' => true],
            ],
        ]);
        app(\WildFoundry\CodeWeaver\Compiler\CompilerPipeline::class)->run($definition, runMigrate: true);

        $this->loadGeneratedClasses();

        if (! \Illuminate\Support\Facades\Route::has('notes.index')) {
            require base_path('routes/codeweaver.php');
        }
    }

    /** @test */
    public function test_generated_crud_is_forbidden_without_permission(): void
    {
        $this->compileNotes();
        $user = $this->user('nobody@example.com');
        $this->actingAs($user);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);

        (new \App\Livewire\Notes\IndexNotes())->render();
    }

    /** @test */
    public function test_created_by_is_set_on_authenticated_create(): void
    {
        $this->compileNotes();
        $user = $this->user('owner@example.com');
        app(AccessManager::class)->assignRole($user, 'company_admin');
        $this->actingAs($user);

        $note = app(CompanyContext::class)->runFor($this->companyB->id, fn () => \App\Models\Note::create([
            'title' => 'Owned note',
        ]));

        $this->assertSame($user->getAuthIdentifier(), (int) $note->created_by);
    }

    /** @test */
    public function test_own_scope_lists_and_edits_only_owned_records(): void
    {
        $this->compileNotes();

        $owner = $this->user('owner@example.com');
        app(AccessManager::class)->assignRole($owner, 'company_admin');
        app(AccessManager::class)->grant($owner, 'crud.view', 'allow', 'own');
        app(AccessManager::class)->grant($owner, 'crud.edit', 'allow', 'own');

        $colleague = $this->user('colleague@example.com');
        app(AccessManager::class)->assignRole($colleague, 'company_admin');

        $owned = app(CompanyContext::class)->runFor($this->companyB->id, function () use ($owner) {
            $this->actingAs($owner);

            return \App\Models\Note::create(['title' => 'Mine']);
        });
        $foreign = app(CompanyContext::class)->runFor($this->companyB->id, function () use ($colleague) {
            $this->actingAs($colleague);

            return \App\Models\Note::create(['title' => 'Theirs']);
        });

        $this->actingAs($owner);
        app(CompanyContext::class)->runFor($this->companyB->id, fn () => Livewire::test(\App\Livewire\Notes\IndexNotes::class))
            ->assertViewHas('items', function ($items) {
                $titles = $items->getCollection()->pluck('title')->all();

                return in_array('Mine', $titles) && ! in_array('Theirs', $titles);
            });

        $this->assertTrue($this->authorizer()->can($owner, 'crud.edit', record: $owned));
        $this->assertFalse($this->authorizer()->can($owner, 'crud.edit', record: $foreign));
    }
}
