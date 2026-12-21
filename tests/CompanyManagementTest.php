<?php

namespace WildFoundry\CodeWeaver\Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Orchestra\Testbench\TestCase;
use WildFoundry\CodeWeaver\Http\Livewire\Studio\Settings\CompanyManagement;
use WildFoundry\CodeWeaver\Models\Company;
use WildFoundry\CodeWeaver\Providers\CodeWeaverServiceProvider;
use WildFoundry\CodeWeaver\Services\AccessManager;

/**
 * Lot 1B-b — Studio administration of companies and memberships (CCT §2.1/§3.3):
 * creation with a single default flag, updates, default move, user
 * attach/detach by e-mail, and permission-gated server-side actions.
 */
class CompanyManagementTest extends TestCase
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
        app(AccessManager::class)->registerGates();
    }

    private function user(string $email = 'admin@example.com', bool $admin = true): object
    {
        $model = config('auth.providers.users.model', \App\Models\User::class);

        (new $model())->forceFill([
            'name'     => 'Test User',
            'email'    => $email,
            'password' => Hash::make('secret-password'),
        ])->save();

        $user = $model::where('email', $email)->first();

        if ($admin) {
            app(AccessManager::class)->assignRole($user, AccessManager::ADMIN_ROLE);
        }

        return $user;
    }

    /** @test */
    public function test_authorized_admin_creates_a_default_company(): void
    {
        Company::create(['name' => 'First', 'code' => 'FIRST', 'is_default' => true]);
        $this->actingAs($this->user());

        Livewire::test(CompanyManagement::class)
            ->set('name', 'Company B')
            ->set('code', 'CB')
            ->set('isDefault', true)
            ->call('createCompany')
            ->assertHasNoErrors();

        $this->assertSame(2, Company::count());
        $this->assertSame(1, Company::where('is_default', true)->count());
        $this->assertSame('Company B', Company::where('is_default', true)->value('name'));
        $this->assertSame('CB', Company::where('name', 'Company B')->value('code'));
    }

    /** @test */
    public function test_duplicate_code_is_rejected_and_displayed(): void
    {
        Company::create(['name' => 'First', 'code' => 'FIRST']);
        $this->actingAs($this->user());

        Livewire::test(CompanyManagement::class)
            ->set('name', 'Other')
            ->set('code', 'FIRST')
            ->call('createCompany')
            ->assertHasErrors('code');
    }

    /** @test */
    public function test_set_default_moves_the_single_flag(): void
    {
        Company::create(['name' => 'First', 'code' => 'FIRST', 'is_default' => true]);
        $second = Company::create(['name' => 'Second', 'code' => 'SECOND']);
        $this->actingAs($this->user());

        Livewire::test(CompanyManagement::class)
            ->call('setDefault', $second->id)
            ->assertHasNoErrors();

        $this->assertSame(1, Company::where('is_default', true)->count());
        $this->assertTrue((bool) $second->fresh()->is_default);
    }

    /** @test */
    public function test_update_keeps_the_code_unique_per_company(): void
    {
        Company::create(['name' => 'First', 'code' => 'FIRST']);
        $company = Company::create(['name' => 'Second', 'code' => 'SECOND']);
        $this->actingAs($this->user());

        Livewire::test(CompanyManagement::class)
            ->call('editCompany', $company->id)
            ->set('name', 'Second Renamed')
            ->set('code', 'SECOND')
            ->call('updateCompany')
            ->assertHasNoErrors();

        $this->assertSame('Second Renamed', $company->fresh()->name);
    }

    /** @test */
    public function test_users_are_attached_and_detached_by_email(): void
    {
        $company = Company::create(['name' => 'First', 'code' => 'FIRST']);
        $member  = $this->user('member@example.com', admin: false);
        $this->actingAs($this->user());

        $component = Livewire::test(CompanyManagement::class)
            ->call('selectCompany', $company->id)
            ->set('attachEmail', 'member@example.com')
            ->call('attachUser')
            ->assertHasNoErrors();

        $this->assertTrue($company->users()->whereKey($member->getAuthIdentifier())->exists());

        $component->call('detachUser', $member->getAuthIdentifier());

        $this->assertFalse($company->users()->whereKey($member->getAuthIdentifier())->exists());
    }

    /** @test */
    public function test_unknown_email_is_reported_not_attached(): void
    {
        $company = Company::create(['name' => 'First', 'code' => 'FIRST']);
        $this->actingAs($this->user());

        $component = Livewire::test(CompanyManagement::class)
            ->call('selectCompany', $company->id)
            ->set('attachEmail', 'ghost@example.com')
            ->call('attachUser');

        $this->assertSame(0, $company->users()->count());
        $this->assertStringContainsString('No user', (string) $component->get('error'));
    }

    /** @test */
    public function test_actions_are_denied_without_permission(): void
    {
        $company = Company::create(['name' => 'First', 'code' => 'FIRST']);
        $this->actingAs($this->user('limited@example.com', admin: false));

        Livewire::test(CompanyManagement::class)
            ->set('name', 'Sneaky')
            ->set('code', 'SNEAKY')
            ->call('createCompany');

        $this->assertSame(1, Company::count(), 'A user without the permission must not create companies.');

        Livewire::test(CompanyManagement::class)
            ->call('setDefault', $company->id);

        $this->assertFalse((bool) $company->fresh()->is_default);
    }
}
