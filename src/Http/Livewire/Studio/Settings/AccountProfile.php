<?php

namespace WildFoundry\CodeWeaver\Http\Livewire\Studio\Settings;

use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Validate;
use Livewire\Component;
use Livewire\WithFileUploads;
use WildFoundry\CodeWeaver\Services\TwoFactorManager;
use WildFoundry\CodeWeaver\Services\Totp;

class AccountProfile extends Component
{
    use WithFileUploads;

    public string $name  = '';
    public string $email = '';

    public $photo = null;

    public string $password              = '';
    public string $password_confirmation = '';

    // Two-factor
    public ?string $twoFactorSecret      = null;
    public ?string $twoFactorOtpauth     = null;
    public string $twoFactorConfirmCode  = '';
    public ?array $recoveryCodes         = null;

    public function mount(): void
    {
        $user        = auth()->user();
        $this->name  = $user->name;
        $this->email = $user->email;
    }

    // -------------------------------------------------------------------------
    // Actions
    // -------------------------------------------------------------------------

    public function updateProfile(): void
    {
        $user = auth()->user();

        $validated = $this->validate([
            'name'  => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'unique:users,email,' . $user->id],
            'photo' => ['nullable', 'image', 'max:2048'],
        ]);

        if ($this->photo) {
            $path = $this->photo->store('profile-photos', 'public');
            $user->update(['profile_photo_path' => $path]);
            $this->reset('photo');
        }

        $user->update([
            'name'  => $validated['name'],
            'email' => $validated['email'],
        ]);

        session()->flash('message', 'Profile updated successfully.');
    }

    public function updatePassword(): void
    {
        $this->validate([
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        auth()->user()->update([
            'password' => Hash::make($this->password),
        ]);

        $this->reset(['password', 'password_confirmation']);

        session()->flash('message', 'Password changed successfully.');
    }

    // -------------------------------------------------------------------------
    // Two-factor (TOTP)
    // -------------------------------------------------------------------------

    public function startTwoFactor(TwoFactorManager $twoFactor): void
    {
        $user = auth()->user();

        if ($twoFactor->isEnabled($user)) {
            return;
        }

        $this->twoFactorSecret  = $twoFactor->start($user);
        $this->twoFactorOtpauth = Totp::otpauthUri($this->twoFactorSecret, $user->email);
    }

    public function confirmTwoFactor(TwoFactorManager $twoFactor): void
    {
        $user = auth()->user();

        if (! $this->twoFactorSecret || $twoFactor->isEnabled($user)) {
            return;
        }

        $recoveryCodes = $twoFactor->confirm($user, $this->twoFactorConfirmCode);

        if ($recoveryCodes === null) {
            $this->addError('twoFactorConfirmCode', 'Invalid code — check your authenticator app and try again.');

            return;
        }

        $this->recoveryCodes        = $recoveryCodes;
        $this->twoFactorSecret      = null;
        $this->twoFactorOtpauth     = null;
        $this->twoFactorConfirmCode = '';

        session()->flash('message', 'Two-factor authentication is now enabled.');
    }

    public function disableTwoFactor(TwoFactorManager $twoFactor): void
    {
        $twoFactor->disable(auth()->user());

        $this->recoveryCodes    = null;
        $this->twoFactorSecret  = null;

        session()->flash('message', 'Two-factor authentication disabled.');
    }

    public function regenerateRecoveryCodes(TwoFactorManager $twoFactor): void
    {
        $user = auth()->user();

        if (! $twoFactor->isEnabled($user)) {
            return;
        }

        $this->recoveryCodes = $twoFactor->regenerateRecoveryCodes($user);
    }

    public function getTwoFactorEnabledProperty(): bool
    {
        return app(TwoFactorManager::class)->isEnabled(auth()->user());
    }

    // -------------------------------------------------------------------------
    // Render
    // -------------------------------------------------------------------------

    #[Computed]
    public function twoFactorEnabled(): bool
    {
        $user = auth()->user();

        return $user !== null && app(TwoFactorManager::class)->isEnabled($user);
    }

    public function render()
    {
        return view('codeweaver::livewire.studio.settings.account-profile')
            ->layout('codeweaver::layouts.studio');
    }
}
