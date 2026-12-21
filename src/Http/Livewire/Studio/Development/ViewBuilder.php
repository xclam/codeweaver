<?php

namespace WildFoundry\CodeWeaver\Http\Livewire\Studio\Development;

use Illuminate\Support\Str;
use Livewire\Attributes\On;
use Livewire\Component;
use Throwable;
use WildFoundry\CodeWeaver\Concerns\AuthorizesStudioAccess;
use WildFoundry\CodeWeaver\Models\BuilderEntity;
use WildFoundry\CodeWeaver\Models\BuilderView;
use WildFoundry\CodeWeaver\Services\ScreenCompiler;
use WildFoundry\CodeWeaver\Services\ViewRepository;

/**
 * ViewBuilder — drag & drop screen builder.
 *
 * Left: element palette (from ViewRepository catalog).
 * Center: canvas — elements are reordered with SortableJS, which calls
 *         reorder() with the new id order after each drag.
 * Right: config panel of the selected element (type, bound DB field,
 *        custom HTML/CSS…).
 */
class ViewBuilder extends Component
{
    use AuthorizesStudioAccess;

    public ?string $viewUuid   = null;
    public string  $name       = '';
    public string  $slug       = '';
    public string  $entityUuid = '';
    public array   $elements   = [];

    public ?string $selectedId = null;
    public bool    $isDirty    = false;

    public function mount(?string $uuid = null): void
    {
        $this->authorizeStudioPermission('studio.views.manage');

        if ($uuid) {
            $this->loadView($uuid);
        }
    }

    public function loadView(string $uuid): void
    {
        $view = BuilderView::where('uuid', $uuid)->first();

        if (! $view) {
            $this->dispatch('notify', type: 'error', message: "Screen not found: {$uuid}");
            return;
        }

        $this->viewUuid   = $view->uuid;
        $this->name       = $view->name;
        $this->slug       = $view->slug;
        $this->entityUuid = $view->entity_uuid ?? '';
        $this->elements   = $view->layoutElements();
        $this->isDirty    = false;
    }

    // ── Palette ───────────────────────────────────────────────────────────────

    public function catalog(): array
    {
        return ViewRepository::catalog();
    }

    public function categories(): array
    {
        return ['layout' => 'Layout', 'form' => 'Form', 'advanced' => 'Advanced'];
    }

    public function addElement(string $type): void
    {
        if (! ViewRepository::exists($type)) {
            return;
        }

        $element          = ViewRepository::normalizeElement($type);
        $this->elements[] = $element;
        $this->selectedId = $element['id'];
        $this->isDirty    = true;
    }

    // ── Canvas ────────────────────────────────────────────────────────────────

    public function reorder(array $orderedIds): void
    {
        $map = collect($this->elements)->keyBy('id');

        $ordered = collect($orderedIds)
            ->map(fn ($id) => $map->get($id))
            ->filter()
            ->values()
            ->all();

        // Elements the browser didn't send (defensive) are kept at the end.
        $missing = collect($this->elements)
            ->reject(fn ($e) => in_array($e['id'], $orderedIds, true))
            ->values()
            ->all();

        $this->elements = array_values(array_merge($ordered, $missing));
        $this->isDirty  = true;
    }

    public function removeElement(string $id): void
    {
        $this->elements = array_values(
            array_filter($this->elements, fn ($e) => $e['id'] !== $id)
        );

        if ($this->selectedId === $id) {
            $this->selectedId = null;
        }

        $this->isDirty = true;
    }

    public function selectElement(string $id): void
    {
        $this->selectedId = $id;
    }

    public function duplicateElement(string $id): void
    {
        $index = $this->findIndex($id);

        if ($index === null) {
            return;
        }

        $copy             = $this->elements[$index];
        $copy['id']       = 'el_' . Str::random(10);
        $copy['config']   = $copy['config'];
        array_splice($this->elements, $index + 1, 0, [$copy]);
        $this->selectedId = $copy['id'];
        $this->isDirty    = true;
    }

    public function updated(): void
    {
        $this->isDirty = true;
    }

    public function updatedName(string $value): void
    {
        if (empty($this->slug) || $this->slug === Str::slug($this->name)) {
            $this->slug = Str::slug($value);
        }
    }

    public function selectedElement(): ?array
    {
        $index = $this->selectedId !== null ? $this->findIndex($this->selectedId) : null;

        return $index !== null ? $this->elements[$index] : null;
    }

    /**
     * DB fields of the bound entity, for the config panel dropdowns.
     * Relation foreign keys are bindable too (they are real columns).
     */
    public function boundFields(): array
    {
        if (! $this->entityUuid) {
            return [];
        }

        $entity = BuilderEntity::where('uuid', $this->entityUuid)->first();

        if (! $entity) {
            return [];
        }

        $schema = $entity->schemaData();

        $fields = collect($schema['fields'] ?? [])->pluck('name');

        $relationFks = collect($schema['relations'] ?? [])
            ->filter(fn ($r) => ($r['type'] ?? '') === 'belongsTo')
            ->map(function ($r) {
                if (! empty($r['foreign_key'])) {
                    return $r['foreign_key'];
                }

                return \Illuminate\Support\Str::snake(\Illuminate\Support\Str::singular($r['target'] ?? '')) . '_id';
            })
            ->filter(fn ($fk) => $fk !== '_id');

        return $fields->merge($relationFks)->unique()->values()->all();
    }

    public function entities(): array
    {
        return BuilderEntity::orderBy('name')
            ->get(['uuid', 'name'])
            ->map(fn ($e) => ['uuid' => $e->uuid, 'name' => $e->name])
            ->all();
    }

    // ── Persistence ───────────────────────────────────────────────────────────

    public function saveView(): void
    {
        $this->authorizeStudioPermission('studio.views.manage');

        $this->validate([
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'slug' => ['required', 'string', 'regex:/^[a-z0-9-]{2,60}$/'],
        ]);

        try {
            $repository = app(ViewRepository::class);
            $existing   = $this->viewUuid
                ? BuilderView::where('uuid', $this->viewUuid)->first()
                : null;

            $view = $repository->save(
                [
                    'name'        => $this->name,
                    'slug'        => $this->slug,
                    'entity_uuid' => $this->entityUuid,
                    'layout'      => $this->elements,
                ],
                $existing
            );

            $this->viewUuid = $view->uuid;
            $this->isDirty  = false;
            $this->dispatch('view-saved', uuid: $view->uuid);
            $this->dispatch('notify', type: 'success', message: 'Screen saved.');
        } catch (\InvalidArgumentException $e) {
            $this->addError('name', $e->getMessage());
        }
    }

    public function compileScreen(): void
    {
        $this->authorizeStudioPermission('compile');

        $this->saveView();

        if ($this->getErrorBag()->any()) {
            return;
        }

        try {
            $view = BuilderView::where('uuid', $this->viewUuid)->firstOrFail();

            /** @var ScreenCompiler $compiler */
            $compiler = app(ScreenCompiler::class);
            $result   = $compiler->compile($view);

            \WildFoundry\CodeWeaver\Support\GeneratedCodeLoader::loadRoutes();

            $this->dispatch('notify', type: 'success', message: "Screen compiled → {$result['route']}");
            $this->dispatch('screen-compiled');
        } catch (Throwable $e) {
            $this->dispatch('notify', type: 'error', message: 'Compilation failed: ' . $e->getMessage());
        }
    }

    #[On('element-updated')]
    public function markDirty(): void
    {
        $this->isDirty = true;
    }

    private function findIndex(string $id): ?int
    {
        foreach ($this->elements as $i => $element) {
            if (($element['id'] ?? null) === $id) {
                return $i;
            }
        }

        return null;
    }

    public function render()
    {
        return view('codeweaver::livewire.studio.development.view-builder', [
            'catalog'     => $this->catalog(),
            'categories'  => $this->categories(),
            'entities'    => $this->entities(),
            'boundFields' => $this->boundFields(),
        ])->layout('codeweaver::layouts.studio');
    }
}
