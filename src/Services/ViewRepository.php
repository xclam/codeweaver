<?php

namespace WildFoundry\CodeWeaver\Services;

use Illuminate\Support\Str;
use InvalidArgumentException;
use WildFoundry\CodeWeaver\Models\BuilderView;

/**
 * ViewRepository
 * ──────────────
 * Catalog of screen elements available in the drag & drop builder,
 * plus validation and persistence of screen layouts.
 *
 * A layout is a flat ordered list of elements:
 *   [ ['id' => 'el_xxx', 'type' => 'input', 'config' => [...]], ... ]
 */
class ViewRepository
{
    /**
     * Element catalog: type => [config key => default].
     * The Studio palette and the config panel are generated from this.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function catalog(): array
    {
        return [
            'heading' => [
                'label'    => 'Title',
                'icon'     => 'h2',
                'category' => 'layout',
                'config'   => ['text' => 'Section title', 'level' => '2', 'cssClass' => ''],
            ],
            'text' => [
                'label'    => 'Text',
                'icon'     => 'paragraph',
                'category' => 'layout',
                'config'   => ['text' => 'Some text…', 'cssClass' => ''],
            ],
            'divider' => [
                'label'    => 'Divider',
                'icon'     => 'minus',
                'category' => 'layout',
                'config'   => ['cssClass' => ''],
            ],
            'card' => [
                'label'    => 'Card',
                'icon'     => 'square',
                'category' => 'layout',
                'config'   => ['title' => 'Card', 'cssClass' => ''],
            ],
            'input' => [
                'label'    => 'Input field',
                'icon'     => 'cursor-text',
                'category' => 'form',
                'config'   => ['label' => 'Label', 'name' => '', 'bindField' => '', 'inputType' => 'text', 'placeholder' => '', 'required' => false, 'cssClass' => ''],
            ],
            'textarea' => [
                'label'    => 'Textarea',
                'icon'     => 'bars-3',
                'category' => 'form',
                'config'   => ['label' => 'Label', 'name' => '', 'bindField' => '', 'placeholder' => '', 'rows' => '4', 'cssClass' => ''],
            ],
            'select' => [
                'label'    => 'Select',
                'icon'     => 'chevron-down',
                'category' => 'form',
                'config'   => ['label' => 'Label', 'name' => '', 'bindField' => '', 'options' => '', 'cssClass' => ''],
            ],
            'checkbox' => [
                'label'    => 'Checkbox',
                'icon'     => 'check',
                'category' => 'form',
                'config'   => ['label' => 'Label', 'name' => '', 'bindField' => '', 'cssClass' => ''],
            ],
            'button' => [
                'label'    => 'Button',
                'icon'     => 'cursor-arrow-rays',
                'category' => 'form',
                'config'   => ['label' => 'Submit', 'style' => 'primary', 'cssClass' => ''],
            ],
            'html' => [
                'label'    => 'Raw HTML',
                'icon'     => 'code-bracket',
                'category' => 'advanced',
                'config'   => ['html' => '<p>Custom <strong>HTML</strong></p>', 'cssClass' => ''],
            ],
        ];
    }

    public static function exists(string $type): bool
    {
        return array_key_exists($type, self::catalog());
    }

    /**
     * Normalize a raw element: fill defaults from the catalog.
     *
     * @return array{id: string, type: string, config: array<string, mixed>}
     */
    public static function normalizeElement(string $type, array $config = [], ?string $id = null): array
    {
        if (! self::exists($type)) {
            throw new InvalidArgumentException("Unknown screen element type: {$type}");
        }

        return [
            'id'     => $id ?? ('el_' . Str::random(10)),
            'type'   => $type,
            'config' => array_merge(self::catalog()[$type]['config'], $config),
        ];
    }

    /**
     * Validate and normalize a full layout.
     *
     * @return array<int, array{id: string, type: string, config: array<string, mixed>}>
     */
    public static function validateLayout(array $layout): array
    {
        if (count($layout) > 200) {
            throw new InvalidArgumentException('A screen cannot contain more than 200 elements.');
        }

        $ids = [];

        return array_values(array_map(function ($element) use (&$ids) {
            $type   = is_array($element) ? ($element['type'] ?? '') : '';
            $config = is_array($element) ? ($element['config'] ?? []) : [];

            $normalized = self::normalizeElement($type, is_array($config) ? $config : [], $element['id'] ?? null);

            if (in_array($normalized['id'], $ids, true)) {
                $normalized['id'] = 'el_' . Str::random(10);
            }
            $ids[] = $normalized['id'];

            return $normalized;
        }, $layout));
    }

    public function save(array $data, ?BuilderView $existing = null): BuilderView
    {
        $name = trim($data['name'] ?? '');
        $slug = trim($data['slug'] ?? '') ?: Str::slug($name);

        if ($name === '' || $slug === '') {
            throw new InvalidArgumentException('Screen name and slug are required.');
        }

        if (! preg_match('/^[a-z0-9-]{2,60}$/', $slug)) {
            throw new InvalidArgumentException('Screen slug must be kebab-case (a-z, 0-9, dashes).');
        }

        $layout = self::validateLayout($data['layout'] ?? []);

        $attributes = [
            'name'        => $name,
            'slug'        => $slug,
            'entity_uuid' => $data['entity_uuid'] ?: null,
            'layout'      => json_encode($layout, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status'      => BuilderView::STATUS_DRAFT,
            'compiled_at' => null,
        ];

        if ($existing) {
            $existing->update($attributes);
            return $existing;
        }

        return BuilderView::create($attributes + ['uuid' => (string) Str::uuid()]);
    }
}
