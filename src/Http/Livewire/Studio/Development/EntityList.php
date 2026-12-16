<?php

namespace WildFoundry\CodeWeaver\Http\Livewire\Studio\Development;

use Livewire\Component;
use Livewire\WithPagination;
use WildFoundry\CodeWeaver\Models\BuilderEntity;
use WildFoundry\CodeWeaver\Services\SchemaProcessor;

class EntityList extends Component
{
    use WithPagination;

    public string $search = '';

    protected $queryString = [
        'search' => ['except' => ''],
    ];

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function deleteEntity(int $id, SchemaProcessor $processor): void
    {
        $entity = BuilderEntity::find($id);

        if (! $entity) {
            session()->flash('error', 'Entity not found.');
            return;
        }

        $name = $entity->name;
        $processor->delete($entity);

        session()->flash('message', "Entity '{$name}' deleted successfully.");
    }

    public function render()
    {
        $entities = BuilderEntity::search($this->search)
            ->orderBy('name')
            ->paginate(15);

        return view('codeweaver::livewire.studio.development.entity-list', [
            'entities' => $entities,
        ])->layout('codeweaver::layouts.studio');
    }
}