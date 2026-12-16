<?php

namespace WildFoundry\CodeWeaver\Console\Commands;

use Illuminate\Console\Command;
use WildFoundry\CodeWeaver\Models\BuilderEntity;

class WeaveListCommand extends Command
{
    protected $signature = 'weave:list';
    protected $description = 'List all entities managed by CodeWeaver';

    public function handle(): int
    {
        $entities = BuilderEntity::orderBy('name')->get();

        if ($entities->isEmpty()) {
            $this->line('No entities found.');
            $this->line('Create one via the Studio or: php artisan weave:make path/to/schema.json');
            return self::SUCCESS;
        }

        $this->table(
            ['UUID (short)', 'Entity', 'Table', 'Status', 'Compiled At'],
            $entities->map(fn($e) => [
                substr($e->uuid, 0, 8) . '…',
                $e->name,
                $e->table_name,
                $e->is_compiled ? 'compiled' : 'draft',
                $e->compiled_at?->format('Y-m-d H:i') ?? '—',
            ])->all()
        );

        return self::SUCCESS;
    }
}