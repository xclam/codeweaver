<?php

namespace WildFoundry\CodeWeaver\Http\Livewire\Studio\Settings;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Component;
use WildFoundry\CodeWeaver\Mail\UserWelcomeMail;
use WildFoundry\CodeWeaver\Services\TwoFactorManager;

/**
 * UserManagement — create host-app users from the Studio.
 *
 * Creating a user sends the generated password by e-mail; if the mail
 * transport fails (or the admin chooses to), a temporary password is
 * generated and shown once to the admin so it can be handed over manually.
 */
class UserManagement extends Component
{
    public string $createEmail      = '';
    public string $createFirstName  = '';
    public string $createLastName   = '';
    public array $createRoles       = [];

    public ?string $issuedPassword  = null;
    public ?string $issuedFor       = null;
    public ?string $notice          = null;

    public function usersProperty()
    {
        $userModel = $this->userModel();

        if (! class_exists($userModel)) {
            return collect();
        }

        $userRoleRows = DB::table('builder_user_role')->get();
        $byUser       = $userRoleRows->groupBy('user_id');

        return $userModel::query()
            ->orderBy('id')
            ->limit(200)
            ->get()
            ->map(function ($user) use ($byUser) {
                $user->builderRoleIds = $byUser->get($user->getAuthIdentifier(), collect())
                    ->pluck('role_id')
                    ->all();
                $user->twoFactorEnabled = $user->two_factor_secret !== null
                    && $user->two_factor_confirmed_at !== null;

                return $user;
            });
    }

    public function rolesProperty()
    {
        return \WildFoundry\CodeWeaver\Models\BuilderRole::orderBy('id')->get();
    }

    public function createUser(): void
    {
        $this->authorizeManage();

        $userModel = $this->userModel();

        if (! class_exists($userModel)) {
            $this->notice = 'Host user model not found.';
            return;
        }

        $this->validate([
            'createEmail'     => ['required', 'email', 'unique:users,email'],
            'createFirstName' => ['required', 'string', 'max:100'],
            'createLastName'  => ['required', 'string', 'max:100'],
            'createRoles'     => ['array'],
        ]);

        $password = $this->generatePassword();
        $email    = strtolower($this->createEmail);

        $user = (new $userModel())->forceFill([
            'name'     => trim($this->createFirstName . ' ' . $this->createLastName),
            'email'    => $email,
            'password' => \Illuminate\Support\Facades\Hash::make($password),
        ]);
        $user->save();

        if (\Illuminate\Support\Facades\Schema::hasColumn($user->getTable(), 'first_name')) {
            $user->forceFill([
                'first_name' => trim($this->createFirstName),
                'last_name'  => trim($this->createLastName),
            ])->save();
        }

        foreach ($this->createRoles as $roleSlug) {
            app(\WildFoundry\CodeWeaver\Services\AccessManager::class)->assignRole($user, $roleSlug);
        }

        $this->issuedPassword = $password;
        $this->issuedFor      = $email;
        $this->notice         = $this->sendCredentials($user, $password, temporary: false)
            ? 'User created. Credentials sent by e-mail.'
            : 'User created. E-mail delivery failed — the password below works right now.';

        $this->reset(['createEmail', 'createFirstName', 'createLastName', 'createRoles']);
    }

    public function issueTempPassword(int $userId): void
    {
        $this->authorizeManage();

        $user = $this->userModel()::find($userId);

        if (! $user) {
            return;
        }

        $password = $this->generatePassword();

        $user->forceFill(['password' => \Illuminate\Support\Facades\Hash::make($password)])->save();

        $this->issuedPassword = $password;
        $this->issuedFor      = $user->email;
        $this->notice         = $this->sendCredentials($user, $password, temporary: true)
            ? 'Temporary password generated and sent by e-mail.'
            : 'Temporary password generated. E-mail delivery failed — the password below works right now.';
    }

    public function disableTwoFactor(int $userId): void
    {
        $this->authorizeManage();

        $user = $this->userModel()::find($userId);

        if ($user) {
            app(TwoFactorManager::class)->disable($user);
        }
    }

    public function resetIssued(): void
    {
        $this->reset(['issuedPassword', 'issuedFor', 'notice']);
    }

    // -------------------------------------------------------------------------

    private function sendCredentials($user, string $password, bool $temporary): bool
    {
        try {
            Mail::to($user->email)->send(new UserWelcomeMail(
                email: $user->email,
                password: $password,
                loginUrl: route('codeweaver.login'),
                temporary: $temporary,
            ));

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * Readable but strong password: groups of letters + digits + separators.
     */
    private function generatePassword(int $groups = 3): string
    {
        $letters = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ';
        $digits  = '23456789';
        $blocks  = [];

        for ($g = 0; $g < $groups; $g++) {
            $block = '';

            for ($i = 0; $i < 4; $i++) {
                $block .= $letters[random_int(0, strlen($letters) - 1)];
            }

            for ($i = 0; $i < 2; $i++) {
                $block .= $digits[random_int(0, strlen($digits) - 1)];
            }

            $blocks[] = $block;
        }

        return implode('-', $blocks);
    }

    private function userModel(): string
    {
        return config('auth.providers.users.model', \App\Models\User::class);
    }

    private function authorizeManage(): void
    {
        if (! auth()->user()?->can('studio.users.manage')) {
            abort(403);
        }
    }

    public function render()
    {
        return view('codeweaver::livewire.studio.settings.user-management', [
            'users' => $this->usersProperty(),
            'roles' => $this->rolesProperty(),
        ])->layout('codeweaver::layouts.studio');
    }
}
