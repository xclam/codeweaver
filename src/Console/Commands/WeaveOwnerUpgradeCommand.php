<?php

namespace WildFoundry\CodeWeaver\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use WildFoundry\CodeWeaver\Models\BuilderEntity;

/**
 * weave:owner-upgrade — brings entities compiled before record-level
 * authorization (Lot C-1) under the 'own' record scope (CCT §4.2):
 * adds a nullable indexed created_by column when missing (idempotent).
 * Existing rows keep created_by null: their owner is unknowable, so only
 * 'company'/'all'-scoped users see them until they are re-saved by an owner.
 */
class WeaveOwnerUpgradeCommand extends Command
{
    protected $signature = 'weave:owner-upgrade
                            {entity? : Entity name (PascalCase). Omit to upgrade every compiled entity.}';

    protected $description = 'Add the created_by ownership column to entities compiled before Lot C-1';

    public function handle(): int
    {
        $name = $this->argument('entity');

        $entities = BuilderEntity::query()
            ->when($name !== null, fn ($query) => $query->where('name', $name))
            ->orderBy('name')
            ->get();

        if ($entities->isEmpty()) {
            $this->warn($name !== null
                ? "Entity not found: {$name}"
                : 'No compiled entity found.');

            return self::SUCCESS;
        }

        foreach ($entities as $entity) {
            $table = $entity->table_name;

            if (! Schema::hasTable($table)) {
                $this->warn("[{$entity->name}] table missing, skipped: {$table}");
                continue;
            }

            if (Schema::hasColumn($table, 'created_by')) {
                $this->line("[{$entity->name}] already owner-aware, skipped.");
                continue;
            }

            Schema::table($table, function ($tableBlueprint) {
                $tableBlueprint->unsignedBigInteger('created_by')->nullable()->index();
            });

            $this->info("[{$entity->name}] created_by added (existing rows left unowned).");
        }

        return self::SUCCESS;
    }
}
