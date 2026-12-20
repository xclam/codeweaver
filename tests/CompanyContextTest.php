<?php

namespace WildFoundry\CodeWeaver\Tests;

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Orchestra\Testbench\TestCase;
use WildFoundry\CodeWeaver\Concerns\BelongsToCompany;
use WildFoundry\CodeWeaver\Exceptions\CompanyContextRequired;
use WildFoundry\CodeWeaver\Providers\CodeWeaverServiceProvider;
use WildFoundry\CodeWeaver\Services\CompanyContext;

class CompanyContextTest extends TestCase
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

    protected function setUp(): void
    {
        parent::setUp();

        // Reset the database between tests (required on persistent MySQL CI).
        $this->artisan('db:wipe', ['--database' => 'testing']);

        $this->loadLaravelMigrations(['--database' => 'testing']);

        Artisan::call('migrate', ['--database' => 'testing']);
    }

    // ── Test fixture: a tenant-aware model ──────────────────────────────────

    private function createTenantTable(): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('test_documents')) {
            \Illuminate\Support\Facades\Schema::create('test_documents', function ($table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->string('title');
                $table->timestamps();
            });
        }
    }

    private function tenantModelClass(): string
    {
        $this->createTenantTable();

        if (! class_exists('TestTenantDocument')) {
            eval(<<<'PHP'
            class TestTenantDocument extends Illuminate\Database\Eloquent\Model
            {
                use WildFoundry\CodeWeaver\Concerns\BelongsToCompany;

                protected $table = 'test_documents';
                protected $guarded = [];
            }
            PHP);
        }

        return 'TestTenantDocument';
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function createUser(string $email = 'user@example.com'): User
    {
        $user = new User();
        $user->forceFill([
            'name'     => 'Test User',
            'email'    => $email,
            'password' => bcrypt('password'),
        ])->save();

        return $user->fresh();
    }

    private function attach(int $userId, int $companyId, bool $default = false): void
    {
        DB::table('company_user')->insert([
            'company_id' => $companyId,
            'user_id'    => $userId,
            'is_default' => $default,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createCompany(string $code, bool $default = false): object
    {
        return \WildFoundry\CodeWeaver\Models\Company::create([
            'name'       => "Company {$code}",
            'code'       => $code,
            'is_default' => $default,
        ]);
    }

    // ── Migrations & weave:init ──────────────────────────────────────────────

    /** @test */
    public function test_company_tables_exist(): void
    {
        foreach (['companies', 'company_user'] as $table) {
            $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable($table), "Table {$table} missing");
        }

        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('builder_menus', 'company_id'));
    }

    /** @test */
    public function test_weave_init_creates_default_company_and_attaches_admin(): void
    {
        Artisan::call('weave:init', [
            '--email'         => 'boss@example.com',
            '--password'      => 'super-secret-42',
            '--no-interaction' => true,
        ]);

        $default = \WildFoundry\CodeWeaver\Models\Company::where('is_default', true)->first();
        $this->assertNotNull($default, 'Default company not created');

        $superadmin = User::where('email', 'boss@example.com')->first();
        $this->assertTrue(
            DB::table('company_user')->where('company_id', $default->id)->where('user_id', $superadmin->id)->exists(),
            'Superadmin not attached to the default company'
        );
    }

    /** @test */
    public function test_weave_init_default_company_is_idempotent(): void
    {
        Artisan::call('weave:init', ['--email' => 'a@example.com', '--password' => 'password-a', '--no-interaction' => true]);
        Artisan::call('weave:init', ['--email' => 'b@example.com', '--password' => 'password-b', '--no-interaction' => true]);

        $this->assertSame(1, \WildFoundry\CodeWeaver\Models\Company::where('is_default', true)->count());
    }

    // ── Context resolution (server-side only) ────────────────────────────────

    /** @test */
    public function test_context_resolves_to_user_default_company(): void
    {
        $context = app(CompanyContext::class);
        $user    = $this->createUser();

        $first  = $this->createCompany('F1');
        $second = $this->createCompany('F2');
        $this->attach($user->id, $first->id, true);
        $this->attach($user->id, $second->id);

        $resolved = $context->resolveFor($user);

        $this->assertNotNull($resolved);
        $this->assertSame($first->id, $resolved->id);
        $this->assertSame($first->id, session(CompanyContext::SESSION_KEY));
    }

    /** @test */
    public function test_switch_requires_membership(): void
    {
        $context = app(CompanyContext::class);
        $user    = $this->createUser();

        $mine    = $this->createCompany('MINE');
        $foreign = $this->createCompany('FOREIGN');
        $this->attach($user->id, $mine->id, true);

        $this->assertTrue($context->switchTo($user, $mine->id));
        $this->assertFalse($context->switchTo($user, $foreign->id), 'Switch must fail without membership');
        $this->assertSame($mine->id, $context->id(), 'Context must not change on failed switch');
    }

    /** @test */
    public function test_session_company_without_membership_is_ignored(): void
    {
        $context = app(CompanyContext::class);
        $user    = $this->createUser();

        $foreign = $this->createCompany('FOREIGN');
        $default = $this->createCompany('DEFAULT', true);
        $this->attach($user->id, $default->id, true);

        // An attacker puts a foreign company id in the session.
        session([CompanyContext::SESSION_KEY => $foreign->id]);

        $resolved = $context->resolveFor($user);

        $this->assertNotNull($resolved);
        $this->assertSame($default->id, $resolved->id, 'Session value must never beat membership');
    }

    /** @test */
    public function test_guest_has_no_context(): void
    {
        $context = app(CompanyContext::class);

        $this->assertNull($context->resolveFor(null));
        $this->assertFalse($context->isEstablished());
    }

    // ── Structural isolation (Global Scope + creating hook) ─────────────────

    /** @test */
    public function test_tenant_reads_are_scoped_to_active_company(): void
    {
        $model    = $this->tenantModelClass();
        $context  = app(CompanyContext::class);
        $user     = $this->createUser();
        $companyA = $this->createCompany('A', true);
        $companyB = $this->createCompany('B');
        $this->attach($user->id, $companyA->id, true);

        // Seed records directly (system path) in both companies.
        $context->runAsSystem(function () use ($model, $companyA, $companyB) {
            (new $model())->forceFill(['company_id' => $companyA->id, 'title' => 'Doc A1'])->save();
            (new $model())->forceFill(['company_id' => $companyA->id, 'title' => 'Doc A2'])->save();
            (new $model())->forceFill(['company_id' => $companyB->id, 'title' => 'Doc B1'])->save();
        });

        $context->resolveFor($user);

        $titles = $model::query()->orderBy('title')->pluck('title')->all();
        $this->assertSame(['Doc A1', 'Doc A2'], $titles, 'Company B records must be invisible');
    }

    /** @test */
    public function test_tenant_access_without_context_fails_by_default(): void
    {
        $model = $this->tenantModelClass();

        $this->expectException(CompanyContextRequired::class);

        $model::query()->count();
    }

    /** @test */
    public function test_client_supplied_company_id_is_not_trusted_on_create(): void
    {
        $model    = $this->tenantModelClass();
        $context  = app(CompanyContext::class);
        $user     = $this->createUser();
        $companyA = $this->createCompany('A', true);
        $companyB = $this->createCompany('B');
        $this->attach($user->id, $companyA->id, true);

        $context->resolveFor($user);

        // The "client" tries to write into company B.
        $record = new $model();
        $record->forceFill(['title' => 'Injected', 'company_id' => $companyB->id]);
        $record->save();

        $this->assertSame($companyA->id, $record->fresh()->company_id, 'company_id must come from the context, not the client');
    }

    /** @test */
    public function test_system_escape_hatch_restores_context(): void
    {
        $model   = $this->tenantModelClass();
        $context = app(CompanyContext::class);
        $user    = $this->createUser();
        $company = $this->createCompany('A', true);
        $this->attach($user->id, $company->id, true);

        $context->resolveFor($user);

        $total = $model::withoutCompanyScoping(fn () => $model::query()->count());
        $this->assertSame(0, $total);

        // Context still established after the system call.
        $this->assertTrue($context->isEstablished());
        $this->assertSame($company->id, $context->id());
    }

    // ── Jobs / CLI: explicit context with try/finally ────────────────────────

    /** @test */
    public function test_run_for_scopes_and_restores_context(): void
    {
        $model    = $this->tenantModelClass();
        $context  = app(CompanyContext::class);
        $companyA = $this->createCompany('A', true);
        $companyB = $this->createCompany('B');

        $context->runAsSystem(function () use ($model, $companyA, $companyB) {
            (new $model())->forceFill(['company_id' => $companyA->id, 'title' => 'A'])->save();
            (new $model())->forceFill(['company_id' => $companyB->id, 'title' => 'B'])->save();
        });

        $seenInB = $context->runFor($companyB->id, fn () => $model::query()->pluck('title')->all());
        $this->assertSame(['B'], $seenInB);

        // After the job, no context remains (worker hygiene, CDC §2.2).
        $this->assertFalse($context->isEstablished());
    }

    /** @test */
    public function test_run_for_rejects_unknown_company(): void
    {
        $this->expectException(CompanyContextRequired::class);

        app(CompanyContext::class)->runFor(999999, fn () => 'never');
    }

    /** @test */
    public function test_run_for_restores_context_after_exception(): void
    {
        $context = app(CompanyContext::class);
        $company = $this->createCompany('A', true);

        try {
            $context->runFor($company->id, function () {
                throw new \RuntimeException('job failed');
            });
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertFalse($context->isEstablished(), 'Context must be released even on failure');
    }

    // ── HTTP: middleware + switch endpoint ───────────────────────────────────

    /** @test */
    public function test_studio_requires_company_context(): void
    {
        $user = $this->createUser();

        // No membership at all → 403 even when authenticated.
        $this->actingAs($user)
            ->get('/studio')
            ->assertStatus(403);
    }

    /** @test */
    public function test_studio_accessible_with_membership(): void
    {
        $user    = $this->createUser();
        $company = $this->createCompany('A', true);
        $this->attach($user->id, $company->id, true);

        $this->actingAs($user)
            ->get('/studio')
            ->assertOk();
    }

    /** @test */
    public function test_switch_endpoint_rejects_non_member(): void
    {
        $user    = $this->createUser();
        $mine    = $this->createCompany('MINE', true);
        $foreign = $this->createCompany('FOREIGN');
        $this->attach($user->id, $mine->id, true);

        app(CompanyContext::class)->resolveFor($user);

        $this->actingAs($user)
            ->post(route('codeweaver.company.switch'), ['company_id' => $foreign->id])
            ->assertStatus(403);

        $this->assertSame($mine->id, app(CompanyContext::class)->id());
    }

    /** @test */
    public function test_switch_endpoint_accepts_member(): void
    {
        $user    = $this->createUser();
        $first   = $this->createCompany('FIRST', true);
        $second  = $this->createCompany('SECOND');
        $this->attach($user->id, $first->id, true);
        $this->attach($user->id, $second->id);

        $this->actingAs($user)
            ->post(route('codeweaver.company.switch'), ['company_id' => $second->id])
            ->assertRedirect(route('codeweaver.studio.dashboard'));

        $this->assertSame($second->id, app(CompanyContext::class)->id());
        $this->assertSame($second->id, session(CompanyContext::SESSION_KEY));
    }
}
