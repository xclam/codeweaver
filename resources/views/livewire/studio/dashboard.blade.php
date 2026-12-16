<div class="flex flex-col h-full">
    <header class="bg-white border-b shadow-sm py-3 px-6">
        <h1 class="text-xl font-bold text-gray-800">Dashboard</h1>
        <p class="text-xs text-gray-500 uppercase tracking-widest font-semibold">CodeWeaver Studio</p>
    </header>

    <div class="flex-1 overflow-y-auto p-6">
        @php
            $total    = \WildFoundry\CodeWeaver\Models\BuilderEntity::count();
            $compiled = \WildFoundry\CodeWeaver\Models\BuilderEntity::compiled()->count();
            $draft    = \WildFoundry\CodeWeaver\Models\BuilderEntity::draft()->count();
        @endphp

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 max-w-3xl">
            <div class="bg-white rounded-lg shadow-sm border border-gray-200 p-5">
                <p class="text-xs font-bold text-gray-400 uppercase tracking-widest">Total Entities</p>
                <p class="mt-1 text-3xl font-bold text-gray-800">{{ $total }}</p>
            </div>
            <div class="bg-white rounded-lg shadow-sm border border-gray-200 p-5">
                <p class="text-xs font-bold text-gray-400 uppercase tracking-widest">Compiled</p>
                <p class="mt-1 text-3xl font-bold text-green-600">{{ $compiled }}</p>
            </div>
            <div class="bg-white rounded-lg shadow-sm border border-gray-200 p-5">
                <p class="text-xs font-bold text-gray-400 uppercase tracking-widest">Draft</p>
                <p class="mt-1 text-3xl font-bold text-yellow-500">{{ $draft }}</p>
            </div>
        </div>

        <div class="mt-8 max-w-3xl">
            <h2 class="text-sm font-bold text-gray-700 uppercase tracking-widest mb-3">Quick Start</h2>
            <div class="bg-white rounded-lg border border-gray-200 divide-y divide-gray-100">
                <a href="{{ route('codeweaver.studio.development.entities.create') }}"
                   class="flex items-center justify-between px-5 py-4 hover:bg-indigo-50/30 transition group">
                    <span class="text-sm font-medium text-gray-700 group-hover:text-indigo-700">Create a new entity</span>
                    <span class="text-gray-400 group-hover:text-indigo-600">→</span>
                </a>
                <a href="{{ route('codeweaver.studio.development.entities.index') }}"
                   class="flex items-center justify-between px-5 py-4 hover:bg-indigo-50/30 transition group">
                    <span class="text-sm font-medium text-gray-700 group-hover:text-indigo-700">Manage entities</span>
                    <span class="text-gray-400 group-hover:text-indigo-600">→</span>
                </a>
            </div>
        </div>
    </div>
</div>