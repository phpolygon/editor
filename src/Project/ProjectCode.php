<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Project;

use PHPolygon\Editor\Support\Path;
use PHPolygon\Scene\Scene;
use PhpToken;
use RuntimeException;

/**
 * Every game project file the editor process has loaded, and whether what PHP
 * holds in memory still is what the open project has on disk.
 *
 * PHP cannot replace or drop a loaded class. In a long-lived process (vio
 * window, MCP stdio server) a second project with the same class names, or a
 * file changed after it was loaded, can therefore only be run by a fresh
 * process. Static on purpose: it mirrors the class table, which is process-wide.
 */
final class ProjectCode
{
    /** The loaded code is what the open project has on disk. */
    public const CURRENT = 0;

    /** Only scene classes changed: only running a scene needs a fresh process. */
    public const SCENES_STALE = 1;

    /** Anything that runs project code needs a fresh process. */
    public const STALE = 2;

    /** @var array<string, array{project: string, hash: string, names: list<string>}> keyed by real path */
    private static array $loaded = [];

    /**
     * `require_once` for a project file.
     *
     * @throws RuntimeException instead of the uncatchable fatal error when the
     *                          file declares a name that is already taken
     */
    public static function load(string $file, string $projectDir): void
    {
        $real = realpath($file);
        if ($real === false || isset(self::$loaded[$real]) || in_array($real, get_included_files(), true)) {
            require_once $file;

            return;
        }

        $source = (string) file_get_contents($real);
        $names = self::declaredNames($source);
        foreach ($names as $name) {
            if (class_exists($name, false) || interface_exists($name, false) || trait_exists($name, false) || function_exists($name)) {
                throw new RuntimeException("Cannot load {$real}: {$name} is already declared by another file");
            }
        }

        require_once $real;

        self::$loaded[$real] = ['project' => self::key($projectDir), 'hash' => md5($source), 'names' => $names];
    }

    /**
     * How far the loaded code is from what the open project would run.
     *
     * @param  array<string, string>  $psr4Roots  namespace prefix => path relative to the project root
     * @return self::CURRENT|self::SCENES_STALE|self::STALE
     */
    public static function staleness(string $projectDir, array $psr4Roots, string $scenesDir): int
    {
        $project = self::key($projectDir);
        $result = self::CURRENT;

        foreach (self::$loaded as $file => $entry) {
            if ($entry['project'] !== $project) {
                // Another project's code only matters when this one has its own version.
                if (self::declaredHereToo($entry['names'], $projectDir, $psr4Roots, $scenesDir)) {
                    return self::STALE;
                }

                continue;
            }

            clearstatcache(true, $file);
            if (is_file($file) && md5_file($file) === $entry['hash']) {
                continue;
            }
            if (! self::onlyScenes($entry['names'])) {
                return self::STALE;
            }
            $result = self::SCENES_STALE;
        }

        return $result;
    }

    /**
     * @param  list<string>  $names
     * @param  array<string, string>  $psr4Roots
     */
    private static function declaredHereToo(array $names, string $projectDir, array $psr4Roots, string $scenesDir): bool
    {
        foreach ($names as $name) {
            if (is_file(Path::join($scenesDir, self::shortName($name).'.php'))) {
                return true;
            }
            $mapped = false;
            foreach ($psr4Roots as $prefix => $relativePath) {
                if (! is_string($prefix) || ! is_string($relativePath) || ! str_starts_with($name, ltrim($prefix, '\\'))) {
                    continue;
                }
                $mapped = true;
                $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($name, strlen(ltrim($prefix, '\\'))));
                if (is_file(Path::join($projectDir, $relativePath, $relative.'.php'))) {
                    return true;
                }
            }
            // A function has no file of its own: the same namespace may declare it anywhere.
            if ($mapped && function_exists($name)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $names */
    private static function onlyScenes(array $names): bool
    {
        foreach ($names as $name) {
            if (! class_exists($name, false) || ! is_subclass_of($name, Scene::class)) {
                return false;
            }
        }

        return $names !== [];
    }

    private static function shortName(string $name): string
    {
        $slash = strrpos($name, '\\');

        return $slash === false ? $name : substr($name, $slash + 1);
    }

    private static function key(string $projectDir): string
    {
        $real = realpath($projectDir);
        $key = Path::normalize($real === false ? $projectDir : $real);

        return PHP_OS_FAMILY === 'Windows' ? strtolower($key) : $key;
    }

    /**
     * The classes, interfaces, traits, enums and functions a file declares
     * unconditionally (conditional declarations inside blocks are left out).
     *
     * @return list<string>
     */
    public static function declaredNames(string $source): array
    {
        $tokens = array_values(array_filter(
            PhpToken::tokenize($source),
            static fn (PhpToken $token): bool => ! $token->isIgnorable(),
        ));

        $names = [];
        $namespace = '';
        $depth = 0;
        $namespaceDepth = 0;   // 1 inside `namespace X { ... }`
        foreach ($tokens as $i => $token) {
            $next = $tokens[$i + 1] ?? null;
            if ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($token->is('}')) {
                $depth--;
                if ($depth === 0) {
                    $namespaceDepth = 0;
                }
            } elseif ($token->is(T_NAMESPACE) && $depth === 0) {
                $namespace = $next !== null && $next->is([T_STRING, T_NAME_QUALIFIED]) ? $next->text.'\\' : '';
                $after = $tokens[$i + ($namespace === '' ? 1 : 2)] ?? null;
                $namespaceDepth = $after !== null && $after->is('{') ? 1 : 0;
            } elseif ($depth === $namespaceDepth && $token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_FUNCTION])) {
                // `Foo::class`, `new class`, closures and `use function` declare nothing.
                $previous = $tokens[$i - 1] ?? null;
                if ($next !== null && $next->is('&')) {
                    $next = $tokens[$i + 2] ?? null;
                }
                if ($next !== null && $next->is(T_STRING) && ! $previous?->is([T_DOUBLE_COLON, T_NEW, T_USE])) {
                    $names[] = $namespace.$next->text;
                }
            }
        }

        return $names;
    }
}
