<?php

namespace WildFoundry\CodeWeaver\Console\Commands;

use Illuminate\Console\Command;
use RuntimeException;
use WildFoundry\CodeWeaver\Services\CwappExporter;

class WeaveExportCommand extends Command
{
    protected $signature = 'weave:export
                            {--name= : Module name written into the manifest}
                            {--with-children : Include customizable child classes (executable content, CCT §8.1)}
                            {--path= : Target .cwapp path (defaults to storage/codeweaver/exports)}';

    protected $description = 'Export the module as a .cwapp package (schemas, menus, views — no business data)';

    public function handle(CwappExporter $exporter): int
    {
        try {
            $result = $exporter->export(
                moduleName:   $this->option('name'),
                withChildren: (bool) $this->option('with-children'),
                targetPath:   $this->option('path'),
            );
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $manifest = $result['manifest'];

        $this->info("Package written: {$result['path']}");
        $this->table(
            ['Module', 'Format', 'Entities', 'Files', 'Executable files'],
            [[
                $manifest->moduleName,
                'v' . $manifest->formatVersion,
                count($manifest->entities),
                count($manifest->files),
                count(array_filter($manifest->files, fn ($f) => $f['executable'])),
            ]]
        );

        $this->line('No business data, no secrets are included (CCT §8.1).');

        return self::SUCCESS;
    }
}
