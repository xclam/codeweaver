<?php

namespace WildFoundry\CodeWeaver\Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Orchestra\Testbench\TestCase;
use WildFoundry\CodeWeaver\Http\Livewire\Studio\Settings\UserManagement;
use WildFoundry\CodeWeaver\Mail\LoginCodeMail;
use WildFoundry\CodeWeaver\Mail\UserWelcomeMail;
use WildFoundry\CodeWeaver\Models\BuilderRole;
use WildFoundry\CodeWeaver\Providers\CodeWeaverServiceProvider;
use WildFoundry\CodeWeaver\Services\AccessManager;
use WildFoundry\CodeWeaver\Services\AuthCodeManager;
use WildFoundry\CodeWeaver\Services\TwoFactorManager;
use WildFoundry\CodeWeaver\Services\Totp;

class AuthTest extends TestCase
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
        $app['config']->set('app.url', 'http://localhost');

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

        // Gates are registered at boot, before the test migrations run —
        // re-register now that builder_* tables exist.
        app(AccessManager::class)->registerGates();
    }

    private function userModel(): string
    {
        return config('auth.providers.users.model', \App\Models\User::class);
    }

    private function createUser(array $attributes = [])
    {
        $model  = $this->userModel();
        $email  = $attributes['email'] ?? 'user@example.com';

        (new $model())->forceFill(array_merge([
            'name'     => 'Test User',
            'email'    => $email,
            'password' => Hash::make('secret-password'),
        ], $attributes))->save();

        return $model::where('email', $email)->first();
    }

    private function createAdmin(): object
    {
        $user = $this->createUser(['email' => 'admin@example.com', 'name' => 'Admin User']);

        app(AccessManager::class)->assignRole($user, AccessManager::ADMIN_ROLE);

        return $user;
    }

    // -------------------------------------------------------------------------
    // TOTP (unit)
    // -------------------------------------------------------------------------

    /** @test */
    public function test_totp_generates_and_verifies_codes(): void
    {
        $secret = Totp::generateSecret();

        $code = Totp::code($secret);

        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertTrue(Totp::verify($secret, $code));

        // Same period, formatted with spaces
        $this->assertTrue(Totp::verify($secret, substr($code, 0, 3) . ' ' . substr($code, 3)));

        // Different period, outside drift window
        $future = Totp::code($secret, counter: intdiv(time(), Totp::PERIOD) + 5);
        $this->assertFalse(Totp::verify($secret, $future));
    }

    // -------------------------------------------------------------------------
    // Login page & password login
    // -------------------------------------------------------------------------

    /** @test */
    public function test_login_page_renders(): void
    {
        $this->get(route('codeweaver.login'))
            ->assertOk()
            ->assertSee('CodeWeaver');
    }

    /** @test */
    public function test_password_login_succeeds(): void
    {
        $user = $this->createUser();

        $response = $this->post(route('codeweaver.login.post'), [
            'email'    => 'user@example.com',
            'password' => 'secret-password',
        ]);

        $response->assertRedirect(route('codeweaver.studio.dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    /** @test */
    public function test_password_login_rejects_bad_credentials(): void
    {
        $this->createUser();

        $this->from(route('codeweaver.login'))
            ->post(route('codeweaver.login.post'), [
                'email'    => 'user@example.com',
                'password' => 'wrong',
            ])
            ->assertRedirect(route('codeweaver.login'))
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    // -------------------------------------------------------------------------
    // Two-factor
    // -------------------------------------------------------------------------

    /** @test */
    public function test_two_factor_challenge_is_required_and_verified(): void
    {
        $twoFactor = app(TwoFactorManager::class);
        $user      = $this->createUser();

        $secret = $twoFactor->start($user);
        $codes  = $twoFactor->confirm($user, Totp::code($secret));

        $this->assertNotNull($codes);
        $this->assertTrue($twoFactor->isEnabled($user->fresh()));

        // Password OK → challenge, not logged in yet
        $this->post(route('codeweaver.login.post'), [
            'email'    => 'user@example.com',
            'password' => 'secret-password',
        ])->assertRedirect(route('codeweaver.2fa'));

        $this->assertGuest();

        // Wrong code → still on the challenge
        $this->from(route('codeweaver.2fa'))
            ->post(route('codeweaver.2fa.verify'), ['code' => '000000'])
            ->assertRedirect(route('codeweaver.2fa'))
            ->assertSessionHasErrors('code');

        $this->assertGuest();

        // Valid code → logged in
        $this->post(route('codeweaver.2fa.verify'), ['code' => Totp::code($secret)])
            ->assertRedirect(route('codeweaver.studio.dashboard'));

        $this->assertAuthenticatedAs($user);
    }

    /** @test */
    public function test_two_factor_recovery_code_works_once(): void
    {
        $twoFactor = app(TwoFactorManager::class);
        $user      = $this->createUser();

        $secret = $twoFactor->start($user);
        $codes  = $twoFactor->confirm($user, Totp::code($secret));

        $this->post(route('codeweaver.login.post'), [
            'email'    => 'user@example.com',
            'password' => 'secret-password',
        ])->assertRedirect(route('codeweaver.2fa'));

        $this->post(route('codeweaver.2fa.verify'), ['code' => $codes[0]])
            ->assertRedirect(route('codeweaver.studio.dashboard'));

        $this->assertAuthenticatedAs($user);

        // Same recovery code cannot be reused
        $this->post(route('codeweaver.logout'));

        $this->post(route('codeweaver.login.post'), [
            'email'    => 'user@example.com',
            'password' => 'secret-password',
        ])->assertRedirect(route('codeweaver.2fa'));

        $this->from(route('codeweaver.2fa'))
            ->post(route('codeweaver.2fa.verify'), ['code' => $codes[0]])
            ->assertSessionHasErrors('code');

        $this->assertGuest();
    }

    // -------------------------------------------------------------------------
    // Passwordless login by e-mail code
    // -------------------------------------------------------------------------

    /** @test */
    public function test_login_by_email_code(): void
    {
        Mail::fake();
        $user = $this->createUser();

        $this->post(route('codeweaver.code.request'), ['email' => 'USER@example.com'])
            ->assertRedirect(route('codeweaver.code.form'));

        Mail::assertSent(LoginCodeMail::class, function (LoginCodeMail $mail) use ($user) {
            $this->assertSame($user->email, $mail->to[0]["address"]);

            // Consume the exact code that was e-mailed
            $this->post(route('codeweaver.code.verify'), [
                'email' => 'user@example.com',
                'code'  => $mail->code,
            ])->assertRedirect(route('codeweaver.studio.dashboard'));

            return true;
        });

        $this->assertAuthenticatedAs($user);
    }

    /** @test */
    public function test_email_code_is_single_use_and_expires(): void
    {
        $codes = app(AuthCodeManager::class);

        $code = $codes->issueLoginCode('user@example.com');

        $this->assertNotNull($code);
        $this->assertTrue($codes->verifyLoginCode('user@example.com', $code));
        $this->assertFalse($codes->verifyLoginCode('user@example.com', $code));

        // Throttle: a second request within 60s returns null
        $this->assertNull($codes->issueLoginCode('user@example.com'));
    }

    /** @test */
    public function test_email_code_for_unknown_address_does_not_leak(): void
    {
        Mail::fake();

        $this->post(route('codeweaver.code.request'), ['email' => 'ghost@example.com'])
            ->assertRedirect(route('codeweaver.code.form'))
            ->assertSessionHas('status');

        Mail::assertNothingSent();
    }

    // -------------------------------------------------------------------------
    // Forgot / reset password
    // -------------------------------------------------------------------------

    /** @test */
    public function test_forgot_and_reset_password_flow(): void
    {
        Mail::fake();
        $this->createUser();

        $this->post(route('codeweaver.password.email'), ['email' => 'user@example.com'])
            ->assertSessionHas('status');

        Mail::assertSent(\WildFoundry\CodeWeaver\Mail\ResetPasswordMail::class, function ($mail) {
            preg_match('#/studio/password/reset/([^?]+)#', $mail->resetUrl, $m);
            $token = $m[1];

            $this->get(route('codeweaver.password.reset', ['token' => $token, 'email' => 'user@example.com']))
                ->assertOk();

            $this->post(route('codeweaver.password.update'), [
                'token'                 => $token,
                'email'                 => 'user@example.com',
                'password'              => 'new-secret-password',
                'password_confirmation' => 'new-secret-password',
            ])->assertRedirect(route('codeweaver.login'));

            return true;
        });

        // Old password rejected, new one accepted
        $this->post(route('codeweaver.login.post'), [
            'email'    => 'user@example.com',
            'password' => 'secret-password',
        ])->assertSessionHasErrors('email');

        $this->post(route('codeweaver.login.post'), [
            'email'    => 'user@example.com',
            'password' => 'new-secret-password',
        ])->assertRedirect(route('codeweaver.studio.dashboard'));
    }

    // -------------------------------------------------------------------------
    // User management screen
    // -------------------------------------------------------------------------

    /** @test */
    public function test_admin_creates_user_and_receives_password(): void
    {
        Mail::fake();
        $this->actingAs($this->createAdmin());

        Livewire::test(UserManagement::class)
            ->set('createEmail', 'new.user@example.com')
            ->set('createFirstName', 'New')
            ->set('createLastName', 'User')
            ->set('createRoles', ['developer'])
            ->call('createUser')
            ->assertSet('issuedPassword', fn ($value) => is_string($value) && strlen($value) >= 12);

        $created = $this->userModel()::where('email', 'new.user@example.com')->first();

        $this->assertNotNull($created);
        $this->assertSame('New', $created->first_name);
        $this->assertSame('User', $created->last_name);
        $this->assertSame('New User', $created->name);

        Mail::assertSent(UserWelcomeMail::class, fn ($mail) => $mail->to[0]["address"] === 'new.user@example.com');

        // Role assigned through builder_user_role
        $roleIds = app(AccessManager::class)->roleIdsForUser($created);
        $this->assertSame(
            [BuilderRole::where('slug', 'developer')->value('id')],
            $roleIds
        );
    }

    /** @test */
    public function test_admin_generates_visible_temporary_password(): void
    {
        Mail::fake();
        $this->actingAs($this->createAdmin());

        $target = $this->createUser(['email' => 'target@example.com']);

        $component = Livewire::test(UserManagement::class)
            ->call('issueTempPassword', $target->getAuthIdentifier())
            ->assertSet('issuedPassword', fn ($value) => is_string($value) && strlen($value) >= 12);

        $temporary = $component->get('issuedPassword');

        $this->assertTrue(Hash::check($temporary, $target->fresh()->password));

        Mail::assertSent(UserWelcomeMail::class, fn ($mail) => $mail->temporary === true);
    }

    /** @test */
    public function test_user_management_forbidden_without_permission(): void
    {
        $this->actingAs($this->createUser());

        $model = $this->userModel();

        Livewire::test(UserManagement::class)
            ->set('createEmail', 'blocked@example.com')
            ->set('createFirstName', 'Blocked')
            ->set('createLastName', 'User')
            ->call('createUser');

        $this->assertNull($model::where('email', 'blocked@example.com')->first());
    }

    /** @test */
    public function test_admin_can_disable_user_two_factor(): void
    {
        Mail::fake();
        $this->actingAs($this->createAdmin());

        $twoFactor = app(TwoFactorManager::class);
        $target    = $this->createUser(['email' => 'tfa@example.com']);

        $secret = $twoFactor->start($target);
        $twoFactor->confirm($target, Totp::code($secret));
        $this->assertTrue($twoFactor->isEnabled($target->fresh()));

        Livewire::test(UserManagement::class)
            ->call('disableTwoFactor', $target->getAuthIdentifier());

        $this->assertFalse($twoFactor->isEnabled($target->fresh()));
    }

    // -------------------------------------------------------------------------
    // weave:init superadmin
    // -------------------------------------------------------------------------

    /** @test */
    public function test_weave_init_creates_superadmin(): void
    {
        Artisan::call('weave:init', [
            '--email'    => 'boss@example.com',
            '--password' => 'super-secret-42',
            '--no-interaction' => true,
        ]);

        $superadmin = $this->userModel()::where('email', 'boss@example.com')->first();

        $this->assertNotNull($superadmin);
        $this->assertTrue(Hash::check('super-secret-42', $superadmin->password));
        $this->assertTrue(app(AccessManager::class)->userIsAdmin($superadmin));
    }

    /** @test */
    public function test_weave_init_superadmin_is_idempotent(): void
    {
        Artisan::call('weave:init', ['--email' => 'boss@example.com', '--password' => 'first-pass-42', '--no-interaction' => true]);
        Artisan::call('weave:init', ['--email' => 'other@example.com', '--password' => 'second-pass-42', '--no-interaction' => true]);

        $this->assertSame(
            1,
            DB::table('builder_user_role')
                ->join('builder_roles', 'builder_roles.id', '=', 'builder_user_role.role_id')
                ->where('builder_roles.slug', 'admin')
                ->count()
        );

        // First superadmin keeps its password
        $superadmin = $this->userModel()::where('email', 'boss@example.com')->first();
        $this->assertTrue(Hash::check('first-pass-42', $superadmin->password));
    }
}
