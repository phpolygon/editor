<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Scene;

use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Project\ProjectCode;
use Throwable;

/**
 * A `<name>.scene.json` next to a `<name>.php` that declares the same scene
 * class: the pair the glTF import writes. The game loads the class, the editor
 * the JSON, so a save has to write both or neither.
 */
final class SceneTwin
{
    /** @param  array<string, mixed>  $data  the JSON scene */
    public static function path(string $jsonPath, array $data): ?string
    {
        $path = (string) preg_replace('/\.scene\.json$/', '.php', $jsonPath);
        $class = $data['_scene'] ?? null;
        if ($path === $jsonPath || ! is_string($class) || ! is_file($path)) {
            return null;
        }
        foreach (ProjectCode::declaredNames((string) file_get_contents($path)) as $name) {
            if (strcasecmp(ltrim($name, '\\'), ltrim($class, '\\')) === 0) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Why the pair must not be rewritten from the JSON, or null when it may.
     *
     * @param  array<string, mixed>  $data  the JSON scene as it is on disk
     */
    public static function refusal(string $twin, array $data, EditorContext $context): ?string
    {
        $file = basename($twin);
        $source = (string) file_get_contents($twin);
        $reason = DeclarativeSceneFile::handWritten($source);
        if ($reason !== null) {
            return "the game loads {$file}, which is hand-written ({$reason}), so a change to the .scene.json would not reach it";
        }

        $differs = "{$file} and the .scene.json no longer hold the same scene, so writing both would lose what only the class has";
        try {
            ProjectCode::load($twin, $context->projectDir);
            $class = (string) $data['_scene'];
            $built = SceneReader::read(new $class);
            // Checked out with CRLF on Windows; the check expects what the generator writes.
            $check = SceneRoundTripCheck::check($data, str_replace("\r\n", "\n", $source), $context->transpiler);
        } catch (Throwable) {
            return "{$file} could not be run to compare it with the .scene.json";
        }

        return $built['skipped'] === [] && $check['lost'] === [] && $check['changed'] === []
            && self::names($built['data']['entities']) === self::names($data['entities'] ?? [])
            ? null
            : $differs;
    }

    /** @return list<mixed> */
    private static function names(mixed $entities): array
    {
        return array_map(
            static fn (array $entity): array => [$entity['name'] ?? '', self::names($entity['children'] ?? [])],
            is_array($entities) ? array_values($entities) : [],
        );
    }
}
