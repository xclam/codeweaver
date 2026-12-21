<?php

namespace WildFoundry\CodeWeaver\Console\Commands;

use Illuminate\Console\Command;
use WildFoundry\CodeWeaver\Data\CwappManifest;
use WildFoundry\CodeWeaver\Services\CwappImporter;

class WeaveImportCommand extends Command
{
    protected $signature = 'weave:import
                            {file : Path to the .cwapp package}
                            {--apply : Import the declarative content (default: validation only, nothing is written)}';

    protected $description = 'Validate (default) or import a .cwapp package — no code is executed, no migration is run';

    public function handle(CwappImporter $importer): int
    {
        $archivePath = (string) $this->argument('file');
        $apply       = (bool) $this->option('apply');

        $report = $apply
            ? $importer->apply($archivePath)
            : $importer->validate($archivePath);

        $this->renderReport($report, $apply);

        if (! empty($report['errors']) || ! empty($report['conflicts'])) {
            return self::FAILURE;
        }

        if ($apply) {
            $this->info('Declarative content imported. Run `php artisan weave:make <entity>` to compile the entities on this installation (code + differential migrations). No code was executed by the import (CCT §8.2).');
        }

        return self::SUCCESS;
    }

    private function renderReport(array $report, bool $apply): void
    {
        /** @var CwappManifest|null $manifest */
        $manifest = $report['manifest'];

        if ($manifest === null) {
            foreach ($report['errors'] as $error) {
                $this->error($error);
            }

            return;
        }

        $this->info('Package: ' . $manifest->moduleName);
        $this->line("  Format     : v{$manifest->formatVersion}");
        $this->line('  Produced   : ' . $manifest->createdAt);
        $this->line('  Compiler   : ' . $manifest->compilerVersion);
        $this->line('  Entities   : ' . implode(', ', array_column($manifest->entities, 'name')));
        $this->line('  Files      : ' . $report['files']);

        foreach ($report['errors'] as $error) {
            $this->error($error);
        }

        foreach ($report['conflicts'] as $conflict) {
            $this->error('CONFLICT: ' . $conflict);
        }

        foreach ($report['warnings'] as $warning) {
            $this->warn($warning);
        }

        if ($report['ok']) {
            $this->info($apply
                ? 'Import completed.'
                : 'Validation passed — nothing was written. Re-run with --apply to import the declarative content.');
        } else {
            $this->line('Import refused (CCT §8.2): resolve the conflicts above and retry.');
        }
    }
}
