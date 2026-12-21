<?php

namespace WildFoundry\CodeWeaver\Compiler\Steps;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use WildFoundry\CodeWeaver\Compiler\AbstractStep;
use WildFoundry\CodeWeaver\Data\EntityDefinition;
use WildFoundry\CodeWeaver\Exceptions\CompilationException;

/**
 * MenuRegistrationStep
 * ─────────────────────
 * Creates or updates the menu entry for the compiled entity under the
 * "Application" parent in builder_menus. Idempotent: recompiling the same
 * entity updates its existing entry. Rollback only removes an entry this
 * compilation created.
 */
class MenuRegistrationStep extends AbstractStep
{
    private bool $createdNewEntry = false;
    private ?int $menuEntryId     = null;

    public function name(): string
    {
        return 'menu_registration';
    }

    public function handle(EntityDefinition $definition, array &$context): array
    {
        if (! Schema::hasTable('builder_menus')) {
            // Missing table (fresh test env, migrations not run) — skip silently.
            return ['menu_skipped' => true];
        }

        $entitySlug = strtolower($definition->tableName);   // e.g. "invoices"
        $entityName = $definition->name;                    // e.g. "Invoice"
        $routeIndex = $entitySlug . '.index';               // matches RouteRegistrationStep

        $parent = DB::table('builder_menus')
            ->where('slug', 'application')
            ->whereNull('parent_id')
            ->first();

        if (! $parent) {
            throw new CompilationException(
                $definition->name,
                $this->name(),
                'Parent menu "Application" is missing. Run `php artisan weave:init`.'
            );
        }

        // Match by entity only: the parent linkage is installation-specific
        // (e.g. a menu imported from a .cwapp package carries no parent).
        $existing = DB::table('builder_menus')
            ->where('entity', $entityName)
            ->first();

        $label = ucfirst(str_replace('_', ' ', $entitySlug));

        if ($existing) {
            DB::table('builder_menus')
                ->where('id', $existing->id)
                ->update([
                    'label'      => $label,
                    'route_name' => $routeIndex,
                    'parent_id'  => $parent->id,
                    'is_active'  => true,
                    'updated_at' => now(),
                ]);

            $this->menuEntryId     = (int) $existing->id;
            $this->createdNewEntry = false;

            return [
                'menu_entry_id'     => (int) $existing->id,
                'menu_entry_action' => 'updated',
            ];
        }

        $sortOrder = DB::table('builder_menus')
            ->where('parent_id', $parent->id)
            ->max('sort_order') ?? 0;

        $id = DB::table('builder_menus')->insertGetId([
            'label'      => $label,
            'slug'       => $entitySlug,
            'icon'       => 'table-cells',
            'route_name' => $routeIndex,
            'entity'     => $entityName,
            'parent_id'  => $parent->id,
            'sort_order' => (int) $sortOrder + 10,
            'is_active'  => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->menuEntryId     = (int) $id;
        $this->createdNewEntry = true;

        return [
            'menu_entry_id'     => (int) $id,
            'menu_entry_action' => 'created',
        ];
    }

    public function rollback(EntityDefinition $definition, array $context): void
    {
        if ($this->createdNewEntry && $this->menuEntryId !== null) {
            DB::table('builder_menus')->where('id', $this->menuEntryId)->delete();
        }
    }
}
