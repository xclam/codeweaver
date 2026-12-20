<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full bg-gray-50">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ config('app.name') }} — CodeWeaver Studio</title>

    {{-- Self-contained Tailwind build served by the package — the host needs no Vite assets --}}
    <link rel="stylesheet" href="{{ route('codeweaver.assets.css') }}">

    {{-- SortableJS — drag & drop for the screen builder --}}
    <script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.2/Sortable.min.js"></script>

    @livewireStyles
</head>
<body class="h-full font-sans antialiased text-gray-900">

<div class="flex h-screen overflow-hidden">

    {{-- Sidebar --}}
    <aside class="w-64 bg-gray-900 text-white flex-shrink-0 flex flex-col">
        <div class="px-5 py-4 border-b border-gray-800 flex items-center justify-between">
            <span class="text-base font-bold tracking-tight">
                CodeWeaver <span class="text-indigo-400">Studio</span>
            </span>
        </div>
        <div class="flex-1 overflow-y-auto">
            <livewire:codeweaver.studio.sidebar />
        </div>
        <div class="px-5 py-3 border-t border-gray-800 space-y-2">
            @include('codeweaver::partials.company-switcher')
            <div class="flex items-center justify-between">
                <span class="text-xs text-gray-500 truncate">{{ auth()->user()?->email }}</span>
                <form method="POST" action="{{ route('codeweaver.logout') }}">
                    @csrf
                    <button type="submit" class="text-xs text-gray-500 hover:text-white transition">
                        Logout
                    </button>
                </form>
            </div>
        </div>
    </aside>

    {{-- Main content --}}
    <main class="flex-1 flex flex-col min-w-0 overflow-hidden">
        {{ $slot }}
    </main>

</div>

@livewireScripts

</body>
</html>