<?php

namespace WildFoundry\CodeWeaver\Compiler\Steps;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use WildFoundry\CodeWeaver\Compiler\AbstractStep;
use WildFoundry\CodeWeaver\Data\EntityDefinition;
use WildFoundry\CodeWeaver\Data\FieldDefinition;
use WildFoundry\CodeWeaver\Services\StubRenderer;

class BladeGeneratorStep extends AbstractStep
{
    public function __construct(private readonly StubRenderer $renderer) {}

    public function name(): string
    {
        return 'blade_generator';
    }

    public function handle(EntityDefinition $definition, array &$context): array
    {
        $results = [];

        $results = array_merge($results, $this->generateIndexView($definition, $context));
        $results = array_merge($results, $this->generateFormView($definition, $context, 'create'));
        $results = array_merge($results, $this->generateFormView($definition, $context, 'edit'));

        return $results;
    }

    private function generateIndexView(EntityDefinition $definition, array &$context): array
    {
        $headerCells = $definition->fields
            ->map(fn(FieldDefinition $f) => $this->renderHeaderCell($f))
            ->implode("\n");

        // Table data cells use standard Blade {{ $item->field }} — these must pass through the renderer untouched.
        // We pre-build the cell HTML as a raw string (not a stub placeholder) so the renderer never touches it.
        $dataCells = $definition->fields
            ->map(fn(FieldDefinition $f) => $this->renderDataCell($f))
            ->implode("\n");

        $content = $this->renderer->render('blade/index', [
            'entityLabel'    => Str::headline($definition->pluralName()),
            'entitySingular' => $definition->name,
            'routePrefix'    => $definition->lowerPluralName(),
            'headerCells'    => $headerCells,
            'dataCells'      => $dataCells,
            'filterControls' => $this->renderFilterControls($definition),
        ]);

        return ['blade_index_path' => $this->writeView($definition, $context, 'index', $content)];
    }

    private function renderHeaderCell(FieldDefinition $field): string
    {
        $sortParam = addslashes($field->name);

        return <<<BLADE
                    @if(in_array('{$field->name}', \$visibleColumns))
                        <th wire:click="sortBy('{$sortParam}')" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider cursor-pointer select-none">
                            {$field->label}
                            @if(\$sortField === '{$field->name}')<span class="ml-1">{{ \$sortAsc ? '↑' : '↓' }}</span>@endif
                        </th>
                    @endif
        BLADE;
    }

    private function renderDataCell(FieldDefinition $field): string
    {
        $value = in_array($field->type, ['boolean', 'bool'], true)
            ? "{{ \$item->{$field->name} ? '✓' : '—' }}"
            : "{{ \$item->{$field->name} }}";

        return <<<BLADE
                        @if(in_array('{$field->name}', \$visibleColumns))
                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">{$value}</td>
                        @endif
        BLADE;
    }

    private function renderFilterControls(EntityDefinition $definition): string
    {
        return $definition->fields
            ->map(fn(FieldDefinition $f) => $this->renderFilterControl($f))
            ->filter()
            ->implode("\n");
    }

    private function renderFilterControl(FieldDefinition $field): ?string
    {
        $label    = addslashes($field->label);
        $filterId = "filters.{$field->name}";

        $inputClasses = 'mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm focus:ring-indigo-500 focus:border-indigo-500';

        $container = function (string $inner) use ($label): string {
            return <<<HTML
            <div>
                <label class="block text-xs font-medium text-gray-500 uppercase tracking-wide">{$label}</label>
            {$inner}
            </div>
        HTML;
        };

        return match ($field->filterType()) {
            'enum'    => $container($this->renderFilterSelect($filterId, $field->enumValues ?? [], $inputClasses)),
            'boolean' => $container($this->renderFilterSelect($filterId, [1 => 'Yes', 0 => 'No'], $inputClasses)),

            'numeric' => $container(<<<HTML
                <div class="flex items-center gap-2">
                    <input type="number" wire:model.live.debounce.300ms="{$filterId}.min" placeholder="Min" class="{$inputClasses}">
                    <input type="number" wire:model.live.debounce.300ms="{$filterId}.max" placeholder="Max" class="{$inputClasses}">
                </div>
            HTML),

            'date', 'datetime' => $container(<<<HTML
                <div class="flex items-center gap-2">
                    <input type="date" wire:model.live="{$filterId}.min" placeholder="From" class="{$inputClasses}">
                    <input type="date" wire:model.live="{$filterId}.max" placeholder="To" class="{$inputClasses}">
                </div>
            HTML),

            default => null,
        };
    }

    private function renderFilterSelect(string $filterId, array $options, string $classes): string
    {
        $optionTags = '';

        foreach ($options as $value => $optionLabel) {
            $optionTags .= "\n                    <option value=\"{$value}\">{$optionLabel}</option>";
        }

        return <<<HTML
                <select wire:model.live="{$filterId}" class="{$classes}">
                    <option value="">All</option>{$optionTags}
                </select>
        HTML;
    }

    private function generateFormView(EntityDefinition $definition, array &$context, string $action): array
    {
        $isEdit     = $action === 'edit';
        $titleLabel = $isEdit
            ? "Edit {$definition->name}"
            : "Create {$definition->name}";
        $buttonLabel = $isEdit ? 'Update' : 'Save';

        // Build form inputs — these are HTML blocks, generated in PHP, not templated through Blade.
        // Each input is tailored to the field's UI component type.
        $formInputs = $definition->fields
            ->map(fn(FieldDefinition $f) => $this->renderFormInput($f))
            ->implode("\n\n");

        $content = $this->renderer->render('blade/form', [
            'titleLabel'   => $titleLabel,
            'routePrefix'  => $definition->lowerPluralName(),
            'formInputs'   => $formInputs,
            'buttonLabel'  => $buttonLabel,
            'deleteButton' => $isEdit ? $this->renderDeleteButton() : '',
        ]);

        return ["blade_{$action}_path" => $this->writeView($definition, $context, $action, $content)];
    }

    private function renderFormInput(FieldDefinition $field): string
    {
        $wireModel = "wire:model.live=\"{$field->name}\"";
        $errorLine = "@error('{$field->name}') <p class=\"mt-1 text-xs text-red-600\">{{ \$message }}</p> @enderror";

        return match ($field->uiComponent) {
            'textarea' => <<<HTML
            <div>
                <label class="block text-sm font-medium text-gray-700">{$field->label}</label>
                <textarea {$wireModel} rows="4" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm sm:text-sm"></textarea>
                {$errorLine}
            </div>
            HTML,

            'toggle', 'checkbox' => <<<HTML
            <div class="flex items-center gap-2">
                <input type="checkbox" {$wireModel} class="h-4 w-4 text-indigo-600 border-gray-300 rounded">
                <label class="text-sm font-medium text-gray-700">{$field->label}</label>
                {$errorLine}
            </div>
            HTML,

            'select' => $this->renderSelectInput($field, $wireModel, $errorLine),

            'date-picker' => <<<HTML
            <div>
                <label class="block text-sm font-medium text-gray-700">{$field->label}</label>
                <input type="date" {$wireModel} class="mt-1 block w-full border-gray-300 rounded-md shadow-sm sm:text-sm">
                {$errorLine}
            </div>
            HTML,

            'datetime-picker' => <<<HTML
            <div>
                <label class="block text-sm font-medium text-gray-700">{$field->label}</label>
                <input type="datetime-local" {$wireModel} class="mt-1 block w-full border-gray-300 rounded-md shadow-sm sm:text-sm">
                {$errorLine}
            </div>
            HTML,

            'input-number' => <<<HTML
            <div>
                <label class="block text-sm font-medium text-gray-700">{$field->label}</label>
                <input type="number" {$wireModel} class="mt-1 block w-full border-gray-300 rounded-md shadow-sm sm:text-sm">
                {$errorLine}
            </div>
            HTML,

            default => $this->renderTextInput($field, $wireModel, $errorLine),
        };
    }

    private function renderTextInput(FieldDefinition $field, string $wireModel, string $errorLine): string
    {
        $inputType = match ($field->type) {
            'email' => 'email',
            'url'   => 'url',
            default => 'text',
        };

        return <<<HTML
            <div>
                <label class="block text-sm font-medium text-gray-700">{$field->label}</label>
                <input type="{$inputType}" {$wireModel} class="mt-1 block w-full border-gray-300 rounded-md shadow-sm sm:text-sm">
                {$errorLine}
            </div>
        HTML;
    }

    private function renderSelectInput(FieldDefinition $field, string $wireModel, string $errorLine): string
    {
        $options = '';
        if (! empty($field->enumValues)) {
            foreach ($field->enumValues as $value) {
                $options .= "\n                <option value=\"{$value}\">{$value}</option>";
            }
        }

        return <<<HTML
        <div>
            <label class="block text-sm font-medium text-gray-700">{$field->label}</label>
            <select {$wireModel} class="mt-1 block w-full border-gray-300 rounded-md shadow-sm sm:text-sm">
                <option value="">-- Select --</option>{$options}
            </select>
            {$errorLine}
        </div>
        HTML;
    }

    private function renderDeleteButton(): string
    {
        return <<<'HTML'
        <button type="button"
                wire:click="delete"
                wire:confirm="Are you sure you want to delete this record?"
                class="text-red-600 hover:text-red-900 text-sm font-medium">
            Delete permanently
        </button>
        HTML;
    }

    private function writeView(EntityDefinition $definition, array &$context, string $action, string $content): string
    {
        $dir  = resource_path("views/builder-generated/{$definition->lowerPluralName()}");
        $path = "{$dir}/{$action}.blade.php";

        File::ensureDirectoryExists($dir);
        File::put($path, $content);
        $this->trackFile($context, $path);

        return $path;
    }
}