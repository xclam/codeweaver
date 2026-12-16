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
    </div>
</div>