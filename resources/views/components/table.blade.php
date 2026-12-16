@props(['headers', 'rows', 'sortField' => null, 'sortAsc' => true])

<div class="flex flex-col">
    <div class="-my-2 overflow-x-auto sm:-mx-6 lg:-mx-8">
        <div class="inline-block min-w-full py-2 align-middle sm:px-6 lg:px-8">
            <div class="overflow-hidden border-b border-gray-200 shadow sm:rounded-lg">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="w-10 px-6 py-3">
                                <input type="checkbox" wire:model.live="selectAll" class="w-4 h-4 text-indigo-600 border-gray-300 rounded focus:ring-indigo-500">
                            </th>
                            @foreach($headers as $field => $label)
                                <th scope="col" wire:click="sortBy('{{ $field }}')" class="px-6 py-3 text-xs font-medium tracking-wider text-left text-gray-500 uppercase cursor-pointer hover:bg-gray-100">
                                    <div class="flex items-center">
                                        {{ $label }}
                                        @if($sortField === $field)
                                            <span class="ml-2">{{ $sortAsc ? '↑' : '↓' }}</span>
                                        @endif
                                    </div>
                                </th>
                            @endforeach
                            <th scope="col" class="relative px-6 py-3">
                                <span class="sr-only">Actions</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        {{ $slot }}
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>