<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Project;

use PHPolygon\Editor\Support\Path;

/**
 * Registers PSR-4 autoloaders for an opened project's own namespaces.
 *
 * The editor process boots only its own Composer autoloader, so a project's
 * classes — scene base classes, components, systems, and everything a scene
 * references — are otherwise unloadable. Without this, requiring a scene file
 * that `extends` a project base class fatals with "class not found".
 *
 * Shared engine classes keep resolving through the editor's own Composer
 * autoloader, which is registered first; the autoloaders added here only fire
 * for a project's own namespace prefixes.
 */
final class ProjectAutoloader
{
    /** @var array<string, \Closure> Active loaders by "prefix|baseDir" (idempotency). */
    private array $registered = [];

    private string $projectDir = '';

    /**
     * @param  array<string, string>  $psr4Roots  namespace prefix => path relative to the project root
     */
    public function register(string $projectDir, array $psr4Roots): void
    {
        // Only the open project may resolve classes: a project opened earlier
        // could otherwise supply them under the same namespace.
        if ($this->projectDir !== Path::normalize($projectDir)) {
            array_map('spl_autoload_unregister', $this->registered);
            $this->registered = [];
            $this->projectDir = Path::normalize($projectDir);
        }

        foreach ($psr4Roots as $prefix => $relativePath) {
            // A malformed manifest (e.g. psr4Roots given as a JSON list instead
            // of a namespace => path map) yields int keys / non-string values;
            // skip them rather than fataling with a TypeError.
            if (! is_string($prefix) || ! is_string($relativePath)) {
                continue;
            }
            $prefix = ltrim($prefix, '\\');
            if ($prefix === '') {
                continue;
            }

            $baseDir = Path::join($projectDir, $relativePath);
            $key = $prefix.'|'.$baseDir;
            if (isset($this->registered[$key]) || ! is_dir($baseDir)) {
                continue;
            }
            $this->registered[$key] = static function (string $class) use ($prefix, $baseDir, $projectDir): void {
                if (! str_starts_with($class, $prefix)) {
                    return;
                }

                $relative = substr($class, strlen($prefix));
                $file = Path::join($baseDir, str_replace('\\', DIRECTORY_SEPARATOR, $relative).'.php');
                if (is_file($file)) {
                    try {
                        ProjectCode::load($file, $projectDir);
                    } catch (\RuntimeException) {
                        // Its names are taken: the class stays unknown rather than fatal.
                    }
                }
            };
            spl_autoload_register($this->registered[$key]);
        }
    }
}
