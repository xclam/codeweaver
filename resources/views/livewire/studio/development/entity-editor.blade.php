<div class="flex flex-col h-full bg-gray-100">

    {{-- Sticky toolbar --}}
    <header class="bg-white border-b border-gray-300 py-2 px-4 flex justify-between items-center sticky top-0 z-20 shadow-sm">
        <div class="flex items-center space-x-2">
            <button wire:click="saveSchema"
                    wire:loading.attr="disabled"
                    class="bg-white border border-gray-300 hover:bg-gray-50 disabled:opacity-50 text-gray-700 px-4 py-1.5 rounded shadow-sm text-sm font-bold uppercase tracking-wider transition">
                <span wire:loading.remove wire:target="saveSchema">Save</span>
                <span wire:loading wire:target="saveSchema">Saving…</span>
            </button>
            <button wire:click="validateEntity"
                    wire:loading.attr="disabled"
                    class="bg-indigo-600 hover:bg-indigo-700 disabled:opacity-50 text-white px-4 py-1.5 rounded shadow-sm text-sm font-bold uppercase tracking-wider transition">
                <span wire:loading.remove wire:target="validateEntity">⚡ Compile</span>
                <span wire:loading wire:target="validateEntity">Compiling…</span>
            </button>
            <button wire:click="discard"
                    class="bg-white border border-gray-300 text-gray-700 px-4 py-1.5 rounded shadow-sm text-sm font-bold uppercase tracking-wider hover:bg-gray-50 transition">
                Cancel
            </button>
        </div>

        <div class="flex items-center gap-3">
            <span class="text-[10px] font-bold uppercase tracking-widest {{ $isLocked ? 'text-gray-400' : 'text-orange-500' }}">
                {{ $isLocked ? '🔒 Locked (immutable)' : '● Editable' }}
            </span>

            @if($schemaUuid)
                <button wire:click="deleteEntity"
                        wire:confirm="Delete '{{ $entityName }}'? This cannot be undone."
                        class="text-red-500 hover:bg-red-50 px-3 py-1.5 rounded text-sm font-medium transition">
                    Delete
                </button>
            @endif
        </div>
    </header>

    <div class="flex-1 overflow-y-auto p-4 md:p-8">

        {{-- Global validation banner — a save/compile that was blocked must never be silent --}}
        @if($errors->any())
            <div class="mb-4 p-4 bg-red-50 border border-red-200 rounded-lg">
                <p class="text-sm font-semibold text-red-700 mb-2">The entity cannot be saved — fix the following:</p>
                <ul class="list-disc list-inside text-xs text-red-600 space-y-1">
                    @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        {{-- Flash messages --}}
        @if(session('status'))
            <div class="mb-4 px-4 py-3 bg-green-50 border border-green-200 text-green-700 text-sm rounded">
                {{ session('status') }}
            </div>
        @endif

        <div class="max-w-6xl mx-auto bg-white shadow-sm border border-gray-200 rounded min-h-[80vh]">

            {{-- Entity header --}}
            <div class="px-8 py-8 border-b border-gray-100">
                <div class="grid grid-cols-1 md:grid-cols-2 gap-8">

                    {{-- Entity name --}}
                    <div>
                        <label class="block text-[10px] font-bold text-gray-400 uppercase tracking-widest mb-1">
                            Entity Name (Class)
                        </label>
                        <input type="text"
                               wire:model.live.debounce.400ms="entityName"
                               placeholder="e.g. Invoice"
                               class="w-full text-3xl font-bold border-none focus:ring-0 p-0 placeholder-gray-200 text-gray-800">
                        @error('entityName')
                            <p class="mt-1 text-xs text-red-500">{{ $message }}</p>
                        @enderror
                    </div>

                    {{-- Table name --}}
                    <div class="border-l border-gray-100 pl-8">
                        <label class="block text-[10px] font-bold text-gray-500 uppercase tracking-wider mb-1">
                            Database Table
                        </label>
                        <input type="text"
                               wire:model.live="tableName"
                               class="block w-full border-gray-300 rounded-md shadow-sm focus:ring-indigo-500 focus:border-indigo-500 sm:text-sm font-mono">
                        @error('tableName')
                            <p class="mt-1 text-xs text-red-500">{{ $message }}</p>
                        @enderror

                        <div class="mt-4 space-y-3">
                            <label class="flex items-center space-x-3 cursor-pointer">
                                <input type="checkbox"
                                       wire:model="hasTimestamps"
                                       @checked($hasTimestamps)
                                       class="h-4 w-4 text-indigo-600 border-gray-300 rounded">
                                <span class="text-sm text-gray-700 font-medium">Timestamps (created_at / updated_at)</span>
                            </label>

                            <div class="flex items-center gap-4">
                                <span class="text-sm text-gray-700 font-medium">Module type</span>
                                <label class="flex items-center gap-1.5 text-sm cursor-pointer">
                                    <input type="radio" wire:model="moduleType" value="standard"
                                           class="h-4 w-4 text-indigo-600 border-gray-300">
                                    Standard
                                </label>
                                <label class="flex items-center gap-1.5 text-sm cursor-pointer" title="Locked once compiled">
                                    <input type="radio" wire:model="moduleType" value="immutable"
                                           class="h-4 w-4 text-indigo-600 border-gray-300">
                                    Immutable 🔒
                                </label>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Fields tab --}}
            <div class="mt-0" x-data="{ tab: 'fields' }">
                <div class="border-b border-gray-200 px-8">
                    <nav class="flex -mb-px space-x-8">
                        <button @click="tab = 'fields'"
                                :class="tab === 'fields' ? 'border-indigo-500 text-indigo-600' : 'border-transparent text-gray-500 hover:text-gray-700'"
                                class="whitespace-nowrap py-4 px-1 border-b-2 font-bold text-xs uppercase tracking-widest transition">
                            Fields
                        </button>
                        <button @click="tab = 'relations'"
                                :class="tab === 'relations' ? 'border-indigo-500 text-indigo-600' : 'border-transparent text-gray-500 hover:text-gray-700'"
                                class="whitespace-nowrap py-4 px-1 border-b-2 font-bold text-xs uppercase tracking-widest transition">
                            Relations
                        </button>
                    </nav>
                </div>

                <div x-show="tab === 'fields'">
                    @error('fields')
                        <p class="px-8 pt-3 text-xs text-red-500">{{ $message }}</p>
                    @enderror

                    <table class="min-w-full divide-y divide-gray-100">
                        <thead class="bg-gray-50/50">
                            <tr>
                                <th class="w-8 px-2 py-3"></th>{{-- drag handle placeholder --}}
                                <th class="px-6 py-3 text-left text-[10px] font-bold text-gray-400 uppercase tracking-widest">Column (DB)</th>
                                <th class="px-4 py-3 text-left text-[10px] font-bold text-gray-400 uppercase tracking-widest">Label</th>
                                <th class="px-4 py-3 text-left text-[10px] font-bold text-gray-400 uppercase tracking-widest">Type</th>
                                <th class="px-4 py-3 text-center text-[10px] font-bold text-gray-400 uppercase tracking-widest">Nullable</th>
                                <th class="px-4 py-3 text-center text-[10px] font-bold text-gray-400 uppercase tracking-widest">Unique</th>
                                <th class="px-4 py-3 w-20"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach($fields as $index => $field)
                                <tr wire:key="field-{{ $index }}" class="group hover:bg-gray-50/80 transition-colors">

                                    {{-- Reorder --}}
                                    <td class="px-2 py-2 text-center">
                                        <div class="flex flex-col gap-0.5 opacity-0 group-hover:opacity-100 transition">
                                            <button wire:click="moveFieldUp({{ $index }})" class="text-gray-300 hover:text-gray-600 leading-none" title="Move up">↑</button>
                                            <button wire:click="moveFieldDown({{ $index }})" class="text-gray-300 hover:text-gray-600 leading-none" title="Move down">↓</button>
                                        </div>
                                    </td>

                                    {{-- Name --}}
                                    <td class="px-6 py-2">
                                        <input type="text"
                                               wire:model="fields.{{ $index }}.name"
                                               placeholder="e.g. price_ht"
                                               class="w-full border-none focus:ring-0 text-sm font-mono bg-transparent p-1 rounded hover:bg-gray-100 focus:bg-gray-100">
                                        @error("fields.{$index}.name")
                                            <p class="text-xs text-red-500">{{ $message }}</p>
                                        @enderror
                                    </td>

                                    {{-- Label --}}
                                    <td class="px-4 py-2">
                                        <input type="text"
                                               wire:model="fields.{{ $index }}.label"
                                               placeholder="Auto"
                                               class="w-full border-none focus:ring-0 text-sm bg-transparent p-1 rounded hover:bg-gray-100 focus:bg-gray-100">
                                    </td>

                                    {{-- Type --}}
                                    <td class="px-4 py-2">
                                        <select wire:model="fields.{{ $index }}.type"
                                                class="w-full border-none focus:ring-0 text-sm bg-transparent p-1 rounded hover:bg-gray-100 focus:bg-gray-100 cursor-pointer">
                                            @foreach($this->availableTypes as $value => $label)
                                                <option value="{{ $value }}">{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    </td>

                                    {{-- Nullable --}}
                                    <td class="px-4 py-2 text-center">
                                        <input type="checkbox"
                                               wire:model="fields.{{ $index }}.nullable"
                                               class="h-4 w-4 text-indigo-600 border-gray-300 rounded focus:ring-indigo-500">
                                    </td>

                                    {{-- Unique --}}
                                    <td class="px-4 py-2 text-center">
                                        <input type="checkbox"
                                               wire:model="fields.{{ $index }}.unique"
                                               class="h-4 w-4 text-indigo-600 border-gray-300 rounded focus:ring-indigo-500">
                                    </td>

                                    {{-- Delete --}}
                                    <td class="px-4 py-2 text-right">
                                        <button wire:click="removeField({{ $index }})"
                                                class="text-gray-300 hover:text-red-500 transition opacity-0 group-hover:opacity-100">
                                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                      d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/>
                                            </svg>
                                        </button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>

                    @if ($compilationError)
                        <div class="mx-8 my-4 px-4 py-3 bg-red-50 border border-red-200 text-red-700 text-sm rounded">
                            {{ $compilationError }}
                        </div>
                    @endif

                    @if ($showSuccessPanel && $compilationResult)
                        <div class="mx-8 my-4 px-4 py-3 bg-green-50 border border-green-200 text-green-700 text-sm rounded">
                            <p class="font-bold">✅ {{ $compilationResult['entity'] }} compiled.</p>
                            <p class="mt-1 font-mono text-xs">Route: {{ $compilationResult['route'] ?? '—' }}</p>
                            @if(!empty($compilationResult['migrate_output']))
                                <pre class="mt-2 text-[11px] whitespace-pre-wrap">{{ $compilationResult['migrate_output'] }}</pre>
                            @endif
                        </div>
                    @endif

                    <div class="px-8 py-4 bg-gray-50/50 border-t border-gray-100">
                        <button wire:click="addField"
                                class="text-indigo-600 hover:text-indigo-800 text-xs font-bold uppercase tracking-widest flex items-center gap-1 transition">
                            <span class="text-base">+</span> Add Field
                        </button>
                    </div>
                </div>

                {{-- Relations tab (CCT §6.3) --}}
                <div x-show="tab === 'relations'" x-cloak>
                    @error('relations')
                        <p class="px-8 pt-3 text-xs text-red-500">{{ $message }}</p>
                    @enderror

                    <div class="px-8 py-4 space-y-3">
                        @forelse ($relations as $index => $relation)
                            <div class="flex flex-wrap items-end gap-3 bg-white rounded-lg border border-gray-200 p-4" wire:key="relation-{{ $index }}">
                                <div>
                                    <label class="block text-xs font-semibold text-gray-500 uppercase mb-1">Name (model method)</label>
                                    <input type="text" wire:model="relations.{{ $index }}.name" placeholder="author"
                                           class="rounded-md border-gray-300 text-sm w-40">
                                    <p class="text-[11px] text-gray-400 mt-1">camelCase — becomes a method on the generated model.</p>
                                    @error("relations.{$index}.name")<p class="text-xs text-red-500 mt-1">{{ $message }}</p>@enderror
                                </div>
                                <div>
                                    <label class="block text-xs font-semibold text-gray-500 uppercase mb-1">Type</label>
                                    <select wire:model="relations.{{ $index }}.type"
                                            class="rounded-md border-gray-300 text-sm w-44">
                                        <option value="belongsTo">BelongsTo</option>
                                        <option value="hasMany">HasMany</option>
                                        <option value="belongsToMany">BelongsToMany</option>
                                    </select>
                                    @error("relations.{$index}.type")<p class="text-xs text-red-500 mt-1">{{ $message }}</p>@enderror
                                </div>
                                <div>
                                    <label class="block text-xs font-semibold text-gray-500 uppercase mb-1">Target entity (compiled)</label>
                                    <select wire:model="relations.{{ $index }}.target"
                                            class="rounded-md border-gray-300 text-sm w-44">
                                        <option value="">— Select an entity —</option>
                                        @foreach ($this->compiledEntities() as $compiledName)
                                            <option value="{{ $compiledName }}">{{ $compiledName }}</option>
                                        @endforeach
                                    </select>
                                    @error("relations.{$index}.target")<p class="text-xs text-red-500 mt-1">{{ $message }}</p>@enderror
                                </div>
                                <div>
                                    <label class="block text-xs font-semibold text-gray-500 uppercase mb-1">Foreign key (optional)</label>
                                    <input type="text" wire:model="relations.{{ $index }}.foreign_key" placeholder="author_id"
                                           class="rounded-md border-gray-300 text-sm w-40">
                                    <p class="text-[11px] text-gray-400 mt-1">Empty = derived from the target (e.g. author_id).</p>
                                    @error("relations.{$index}.foreign_key")<p class="text-xs text-red-500 mt-1">{{ $message }}</p>@enderror
                                </div>
                                <button wire:click="removeRelation({{ $index }})"
                                        class="text-red-500 hover:text-red-700 text-xs font-bold uppercase mb-2">Remove</button>
                            </div>
                        @empty
                            <p class="text-xs text-gray-400">No relation defined. Compile the target entity first — only compiled entities appear in the target list.</p>
                        @endforelse
                    </div>

                    <div class="px-8 py-4 bg-gray-50/50 border-t border-gray-100">
                        <button wire:click="addRelation"
                                class="text-indigo-600 hover:text-indigo-800 text-xs font-bold uppercase tracking-widest flex items-center gap-1 transition">
                            <span class="text-base">+</span> Add Relation
                        </button>
                    </div>
                </div>
            </div>

        </div>
    </div>
</div>