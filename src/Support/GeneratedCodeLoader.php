<?php

namespace WildFoundry\CodeWeaver\Support;

/**
 * Loads code generated at runtime into the current request.
 *
 * The compiler writes routes/codeweaver.php (and its action classes) AFTER
 * the route collection and the composer autoloader classmap were built, so:
 *  - generated Livewire/model classes may not be autoloadable (authoritative
 *    classmaps, test harnesses) — they are required first;
 *  - route('entity.index') resolves to nothing until the generated routes
 *    file is required — the sidebar calls route() for registered menus.
 */
class GeneratedCodeLoader
{
    /** Base class directories before child directories (children extend bases). */
    private const CLASS_DIRECTORIES = [
        'app/CodeWeaver/Generated',
        'app/Models',
        'app/Livewire',
    ];

    /**
     * Preload generated classes, then (re-)require the generated routes file.
     */
    public static function loadRoutes(): void
    {
        foreach (self::CLASS_DIRECTORIES as $directory) {
            $path = base_path($directory);

            if (! is_dir($path)) {
                continue;
            }

            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($files as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    require_once $file->getPathname();
                }
            }
        }

        $routePath = base_path('routes/codeweaver.php');

        if (file_exists($routePath)) {
            require $routePath;
        }
    }
}
