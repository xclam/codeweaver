<div class="flex flex-col h-full bg-gray-100 p-8">
    <div class="max-w-4xl mx-auto w-full bg-white shadow-sm border border-gray-200 rounded overflow-hidden">

        <header class="px-8 py-5 border-b border-gray-100 flex justify-between items-center">
            <div>
                <h1 class="text-xl font-bold text-gray-800">My Account</h1>
                <p class="text-[10px] font-bold text-gray-400 uppercase tracking-widest">Personal Settings</p>
            </div>
            <button wire:click="updateProfile"
                    wire:loading.attr="disabled"
                    class="bg-indigo-600 text-white px-5 py-2 rounded text-xs font-bold uppercase tracking-widest hover:bg-indigo-700 disabled:opacity-50 transition">
                Save Profile
            </button>
        </header>

        @if(session('message'))
            <div class="mx-8 mt-4 px-4 py-3 bg-green-50 border border-green-200 text-green-700 text-sm rounded">
                {{ session('message') }}
            </div>
        @endif

        <div class="p-8 grid grid-cols-1 md:grid-cols-3 gap-8">

            {{-- Avatar --}}
            <div class="flex flex-col items-center space-y-4">
                <div class="w-28 h-28 rounded-full border-4 border-gray-100 shadow-inner overflow-hidden bg-gray-50 flex items-center justify-center">
                    @if($photo)
                        <img src="{{ $photo->temporaryUrl() }}" class="w-full h-full object-cover" alt="Preview">
                    @elseif(auth()->user()->profile_photo_path)
                        <img src="{{ asset('storage/' . auth()->user()->profile_photo_path) }}" class="w-full h-full object-cover" alt="Avatar">
                    @else
                        <span class="text-3xl text-gray-300 font-bold select-none">{{ mb_strtoupper(mb_substr($name, 0, 1)) }}</span>
                    @endif
                </div>
                <input type="file" wire:model="photo" class="hidden" id="photo-upload" accept="image/*">
                <label for="photo-upload" class="text-xs font-bold text-indigo-600 cursor-pointer hover:underline uppercase tracking-tight">
                    Change photo
                </label>
                @error('photo')
                    <p class="text-xs text-red-500">{{ $message }}</p>
                @enderror
            </div>

            {{-- Profile fields --}}
            <div class="md:col-span-2 space-y-5">
                <div>
                    <label class="block text-[10px] font-bold text-gray-400 uppercase tracking-widest mb-1">Full Name</label>
                    <input type="text" wire:model="name"
                           class="w-full border-gray-300 rounded text-sm focus:ring-indigo-500 focus:border-indigo-500">
                    @error('name') <p class="mt-1 text-xs text-red-500">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-[10px] font-bold text-gray-400 uppercase tracking-widest mb-1">Email</label>
                    <input type="email" wire:model="email"
                           class="w-full border-gray-300 rounded text-sm focus:ring-indigo-500 focus:border-indigo-500">
                    @error('email') <p class="mt-1 text-xs text-red-500">{{ $message }}</p> @enderror
                </div>

                <hr class="border-gray-100">

                <div class="space-y-3">
                    <h3 class="text-xs font-bold text-gray-700 uppercase tracking-wider">Change Password</h3>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div>
                            <input type="password" wire:model="password"
                                   placeholder="New password"
                                   class="w-full border-gray-300 rounded text-sm focus:ring-indigo-500 focus:border-indigo-500">
                            @error('password') <p class="mt-1 text-xs text-red-500">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <input type="password" wire:model="password_confirmation"
                                   placeholder="Confirm new password"
                                   class="w-full border-gray-300 rounded text-sm focus:ring-indigo-500 focus:border-indigo-500">
                        </div>
                    </div>
                    <button wire:click="updatePassword"
                            wire:loading.attr="disabled"
                            class="text-[10px] font-bold text-gray-500 uppercase border border-gray-300 px-3 py-1.5 hover:bg-gray-50 rounded transition disabled:opacity-50">
                        Update password only
                    </button>
                </div>
            </div>

        </div>

        {{-- ── Two-factor authentication ─────────────────────────────────── --}}
        <div class="border-t border-gray-100 p-8">
            <h2 class="text-sm font-bold text-gray-700 uppercase tracking-wider mb-4">Two-Factor Authentication</h2>

            @if ($this->twoFactorEnabled)
                <div class="flex items-center gap-3 mb-4">
                    <span class="inline-flex items-center gap-1.5 bg-green-50 border border-green-200 text-green-700 text-xs font-bold px-3 py-1 rounded">
                        <span class="w-2 h-2 rounded-full bg-green-500"></span> Enabled
                    </span>
                    <p class="text-xs text-gray-400">A code from your authenticator app is required at each sign-in.</p>
                </div>

                @if ($recoveryCodes)
                    <div class="bg-amber-50 border border-amber-300 rounded p-4 mb-4 max-w-md">
                        <p class="text-xs font-bold text-amber-800 uppercase tracking-wider mb-2">Recovery codes — shown only once</p>
                        <div class="grid grid-cols-2 gap-1 font-mono text-sm text-amber-900">
                            @foreach ($recoveryCodes as $code)
                                <span>{{ $code }}</span>
                            @endforeach
                        </div>
                        <p class="text-xs text-amber-700 mt-2">Store them safely — each works exactly once if you lose your device.</p>
                    </div>
                @endif

                <div class="flex gap-3">
                    <button wire:click="regenerateRecoveryCodes" wire:loading.attr="disabled"
                            class="text-[10px] font-bold text-gray-500 uppercase border border-gray-300 px-3 py-1.5 hover:bg-gray-50 rounded transition disabled:opacity-50">
                        Regenerate recovery codes
                    </button>
                    <button wire:click="disableTwoFactor" wire:confirm="Disable two-factor authentication?"
                            class="text-[10px] font-bold text-red-600 uppercase border border-red-200 px-3 py-1.5 hover:bg-red-50 rounded transition disabled:opacity-50">
                        Disable 2FA
                    </button>
                </div>
            @elseif ($twoFactorSecret)
                <div class="max-w-xl space-y-4">
                    <p class="text-xs text-gray-500">1. Add this secret to your authenticator app (Google Authenticator, 1Password, Authy…):</p>
                    <div class="flex items-center gap-4">
                        <img src="https://api.qrserver.com/v1/create-qr-code/?size=140x140&data={{ urlencode($twoFactorOtpauth) }}"
                             alt="QR code" width="140" height="140"
                             class="border border-gray-200 rounded"
                             onerror="this.style.display='none'">
                        <div>
                            <p class="text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Secret</p>
                            <p class="font-mono text-sm bg-gray-50 border border-gray-200 rounded px-3 py-2 select-all">{{ $twoFactorSecret }}</p>
                            <a href="{{ $twoFactorOtpauth }}" class="text-xs text-indigo-600 hover:underline mt-2 inline-block">Open in authenticator app</a>
                        </div>
                    </div>
                    <p class="text-xs text-gray-500">2. Enter the 6-digit code shown by the app to confirm:</p>
                    <div class="flex items-center gap-3">
                        <input type="text" wire:model="twoFactorConfirmCode" maxlength="6" inputmode="numeric"
                               placeholder="000000"
                               class="w-32 border-gray-300 rounded font-mono text-center text-lg focus:ring-indigo-500 focus:border-indigo-500">
                        <button wire:click="confirmTwoFactor" wire:loading.attr="disabled"
                                class="bg-indigo-600 text-white px-5 py-2 rounded text-xs font-bold uppercase tracking-widest hover:bg-indigo-700 disabled:opacity-50 transition">
                            Confirm &amp; enable
                        </button>
                        <button wire:click="$set('twoFactorSecret', null)"
                                class="text-[10px] font-bold text-gray-400 uppercase border border-gray-300 px-3 py-1.5 hover:bg-gray-50 rounded">
                            Cancel
                        </button>
                    </div>
                    @error('twoFactorConfirmCode') <p class="text-xs text-red-500">{{ $message }}</p> @enderror
                </div>
            @else
                <div class="flex items-center gap-4">
                    <span class="inline-flex items-center gap-1.5 bg-gray-100 border border-gray-200 text-gray-500 text-xs font-bold px-3 py-1 rounded">
                        Disabled
                    </span>
                    <button wire:click="startTwoFactor"
                            class="bg-indigo-600 text-white px-5 py-2 rounded text-xs font-bold uppercase tracking-widest hover:bg-indigo-700 transition">
                        Enable 2FA
                    </button>
                </div>
            @endif
        </div>
    </div>
</div>