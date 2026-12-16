<?php

namespace WildFoundry\CodeWeaver\Console\Commands;

use Illuminate\Console\Command;
use WildFoundry\CodeWeaver\Services\SchemaProcessor;

class WeaveRollbackCommand extends Command
{
    protected $signature = 'weave:rollback
                            {uuid : The UUID of the entity schema}
                            {--version= : Version number to restore (omit to list available versions)}';

    protected $description = 'Restore a previous version of an entity schema (does not re-run the compiler)';

    public function handle(SchemaProcessor $processor): int
    {
        $uuid    = $this->argument('uuid');
        $version = $this->option('version');

        $versions = $processor->listVersions($uuid);

        if (empty($versions)) {
            $this->warn("No snapshots found for UUID: {$uuid}");
            return self::FAILURE;
        }

        if ($version === null) {
            $this->line("Available versions for <info>{$uuid}</info>:");
            foreach ($versions as $v) {
                $this->line("  • v{$v}");
            }
            $this->newLine();
            $this->comment("Run with --version=N to restore a specific version.");
            return self::SUCCESS;
        }

        $versionInt = (int) $version;

        if (! in_array($versionInt, $versions, true)) {
            $this->error("Version {$versionInt} does not exist. Available: " . implode(', ', $versions));
            return self::FAILURE;
        }

        if (! $this->confirm("Restore schema {$uuid} to version {$versionInt}? The current schema will be overwritten.")) {
            $this->line('Aborted.');
            return self::SUCCESS;
        }

        $definition = $processor->restore($uuid, $versionInt);

        $this->info("✅ Schema restored to v{$versionInt} for entity <comment>{$definition->name}</comment>");
        $this->warn("The compiled files on disk have NOT been changed. Run weave:make to recompile if needed.");

        return self::SUCCESS;
    }
}