<?php

namespace WildFoundry\CodeWeaver\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use WildFoundry\CodeWeaver\Models\BuilderEntity;
use WildFoundry\CodeWeaver\Models\Company;

/**
 * weave:tenant-upgrade — brings entities compiled before company_id
 * scoping (Lot 1B-a) under tenant isolation (CCT §2.1):
 *   - adds a nullable indexed company_id column when missing (idempotent);
 *   - backfills existing rows with the installation default company.
 */
class WeaveTenantUpgradeCommand extends Command
{
    protected $signature = 'weave:tenant-upgrade
                            {entity? : Entity name (PascalCase). Omit to upgrade every compiled entity.}';

    protected $description = 'Add company_id tenant scoping to entities compiled before Lot 1B-a and backfill the default company';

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

        $defaultCompanyId = Company::query()
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->value('id');

        foreach ($entities as $entity) {
            $table = $entity->table_name;

            if (! Schema::hasTable($table)) {
                $this->warn("[{$entity->name}] table missing, skipped: {$table}");
                continue;
            }

            if (Schema::hasColumn($table, 'company_id')) {
                $this->line("[{$entity->name}] already tenant-aware, skipped.");
                continue;
            }

            Schema::table($table, function ($tableBlueprint) {
                $tableBlueprint->unsignedBigInteger('company_id')->nullable()->index();
            });

            if ($defaultCompanyId === null) {
                $this->warn("[{$entity->name}] company_id added (no default company: rows left null).");
                continue;
            }

            $backfilled = DB::table($table)
                ->whereNull('company_id')
                ->update(['company_id' => $defaultCompanyId]);

            $this->info("[{$entity->name}] company_id added, {$backfilled} row(s) backfilled.");
        }

        return self::SUCCESS;
    }
}
