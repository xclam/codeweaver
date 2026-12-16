<?php

namespace WildFoundry\CodeWeaver\Http\Livewire\Studio\Settings;

use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Validate;
use Livewire\Component;
use Livewire\WithFileUploads;

class AccountProfile extends Component
{
    use WithFileUploads;

    public string $name  = '';
    public string $email = '';

    public $photo = null;

    public string $password              = '';
    public string $password_confirmation = '';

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
    // Render
    // -------------------------------------------------------------------------

    public function render()
    {
        return view('codeweaver::livewire.studio.settings.account-profile')
            ->layout('codeweaver::layouts.studio');
    }
}