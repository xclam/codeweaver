<div class="flex flex-col h-full">

    <header class="bg-white border-b shadow-sm py-3 px-6 flex justify-between items-center">
        <div>
            <h1 class="text-xl font-bold text-gray-800">Entities</h1>
            <p class="text-xs text-gray-500 uppercase tracking-widest font-semibold">Development / Data Models</p>
        </div>

        <div class="flex items-center space-x-4">
            <div class="relative">
                <input type="text"
                       wire:model.live.debounce.300ms="search"
                       placeholder="Search entities…"
                       class="pl-9 pr-4 py-1.5 border-gray-300 rounded-md text-sm focus:ring-indigo-500 focus:border-indigo-500 w-56">
                <div class="absolute left-3 top-2 text-gray-400 pointer-events-none">
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/>
                    </svg>
                </div>
            </div>

            <a href="{{ route('codeweaver.studio.development.entities.create') }}"
               class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded text-sm font-bold uppercase tracking-wider transition flex items-center shadow-sm">
                <span class="mr-1 text-lg leading-none">+</span> New Entity
            </a>
        </div>
    </header>

    <div class="flex-1 overflow-y-auto p-6">

        {{-- Notifications --}}
        @if(session('message'))
            <div class="mb-4 p-3 bg-green-50 border-l-4 border-green-500 text-green-700 text-sm rounded-r">
                {{ session('message') }}
            </div>
        @endif
        @if(session('error'))
            <div class="mb-4 p-3 bg-red-50 border-l-4 border-red-500 text-red-700 text-sm rounded-r">
                {{ session('error') }}
            </div>
        @endif

        <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden">
            <table class="min-w-full divide-y divide-gray-200">
                <thead class="bg-gray-50">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-bold text-gray-400 uppercase tracking-widest">Model</th>
                        <th class="px-6 py-3 text-left text-xs font-bold text-gray-400 uppercase tracking-widest">Table</th>
                        <th class="px-6 py-3 text-left text-xs font-bold text-gray-400 uppercase tracking-widest">Status</th>
                        <th class="px-6 py-3 text-left text-xs font-bold text-gray-400 uppercase tracking-widest">Compiled at</th>
                        <th class="px-6 py-3 text-right text-xs font-bold text-gray-400 uppercase tracking-widest">Actions</th>
                    </tr>
                </thead>
                <tbody class="bg-white divide-y divide-gray-100">
                    @forelse($entities as $entity)
                        <tr wire:key="{{ $entity->id }}" class="hover:bg-indigo-50/30 transition-colors">
                            <td class="px-6 py-4 whitespace-nowrap">
                                <a href="{{ route('codeweaver.studio.development.entities.edit', $entity->uuid) }}"
                                   class="text-sm font-bold text-indigo-600 hover:underline">
                                    {{ $entity->name }}
                                </a>
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600 font-mono">
                                {{ $entity->table_name }}
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap">
                                @if($entity->status === 'compiled')
                                    <span class="px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800 border border-green-200">
                                        Compiled
                                    </span>
                                @else
                                    <span class="px-2.5 py-0.5 rounded-full text-xs font-medium bg-yellow-100 text-yellow-800 border border-yellow-200">
                                        Draft
                                    </span>
                                @endif
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap text-xs text-gray-400">
                                {{ $entity->compiled_at?->diffForHumans() ?? '—' }}
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium space-x-3">
                                <a href="{{ route('codeweaver.studio.development.entities.edit', $entity->uuid) }}"
                                   class="text-gray-400 hover:text-indigo-600 transition">Edit</a>
                                <button wire:click="deleteEntity({{ $entity->id }})"
                                        wire:confirm="Delete '{{ $entity->name }}'? This cannot be undone."
                                        class="text-gray-400 hover:text-red-600 transition">
                                    Delete
                                </button>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-6 py-16 text-center text-gray-400">
                                <svg class="mx-auto h-10 w-10 text-gray-300 mb-3" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1"
                                          d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"/>
                                </svg>
                                <span class="block font-medium text-sm">No entities yet.</span>
                                <a href="{{ route('codeweaver.studio.development.entities.create') }}"
                                   class="mt-1 inline-block text-indigo-600 hover:underline text-sm">
                                    Create your first data model →
                                </a>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="mt-4">
            {{ $entities->links() }}
        </div>
    </div>
</div>