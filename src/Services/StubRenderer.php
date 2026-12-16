<?php

namespace WildFoundry\CodeWeaver\Services;

use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Renders stub templates with placeholder replacement.
 *
 * CRITICAL DESIGN NOTE — Blade collision problem:
 * Blade uses {{ $var }} syntax. Our stubs for PHP classes use the same
 * {{ placeholder }} syntax. When Laravel loads a stub file as a Blade view
 * it would attempt to compile our placeholders as Blade expressions, causing
 * ParseErrors or producing empty strings.
 *
 * Solution: stubs for PHP class files use a distinct delimiter: [[ placeholder ]]
 * Stubs for actual Blade views (which WILL be compiled by Blade later) use
 * @[[ placeholder ]] for our replacements, and keep {{ $var }} intact for
 * runtime Blade expressions. The renderer strips @[[ ... ]] → value.
 *
 * Delimiter convention:
 *   PHP class stubs  : [[ variable_name ]]  (never touched by Blade)
 *   Blade view stubs : @[[ variable_name ]] (replaced before the file is written;
 *                      {{ $expr }} lines are passed through unchanged)
 */
class StubRenderer
{
    private string $stubsBasePath;

    public function __construct()
    {
        $this->stubsBasePath = __DIR__ . '/../../stubs';
    }

    /**
     * Render a stub file with the provided replacements.
     *
     * @param  string               $stubName    Relative to stubs/, without .stub extension
     * @param  array<string, string> $replacements Key-value pairs of placeholder => value
     */
    public function render(string $stubName, array $replacements): string
    {
        $stub    = $this->loadStub($stubName);
        $content = $this->replace($stub, $replacements);

        // Safety: no unreplaced placeholders should remain
        $this->assertNoOrphanedPlaceholders($content, $stubName);

        return $content;
    }

    private function loadStub(string $name): string
    {
        $path = "{$this->stubsBasePath}/{$name}.stub";

        if (! File::exists($path)) {
            throw new RuntimeException("Stub not found: {$name} (expected at {$path})");
        }

        return File::get($path);
    }

    private function replace(string $content, array $replacements): string
    {
        foreach ($replacements as $key => $value) {
            // Support both delimiter styles from a single call
            $content = str_replace(
                ['[[' . " {$key} " . ']]', '@[[' . " {$key} " . ']]'],
                [(string) $value, (string) $value],
                $content
            );
        }

        return $content;
    }

    private function assertNoOrphanedPlaceholders(string $content, string $stubName): void
    {
        // Match [[ ... ]] and @[[ ... ]] but NOT {{ $blade }} expressions
        if (preg_match('/@?\[\[\s*\w+\s*\]\]/', $content, $matches)) {
            throw new RuntimeException(
                "Stub '{$stubName}' has unreplaced placeholder: {$matches[0]}"
            );
        }
    }
}