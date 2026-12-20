<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Scene;

use ErrorException;
use PHPolygon\ECS\Serializer\AttributeSerializer;
use PHPolygon\Editor\Support\HeadlessEngine;
use PHPolygon\Scene\Scene;
use PHPolygon\Scene\Transpiler\SceneTranspiler;
use RuntimeException;
use Throwable;

/**
 * Runs a generated PHP scene before it is written and compares what it builds
 * with the document it came from.
 *
 * The scene file is produced by the installed engine's generator, and a value it
 * cannot express either vanishes or turns into a file that does not load. Both
 * are invisible at save time, so the check is by behaviour rather than by engine
 * version: an engine that writes a component correctly passes.
 *
 * `lost` means the save must not happen: the file does not load, or a value
 * comes back missing, as the default, or with fewer elements. `changed` is a
 * value that survives in another form (a constructor that normalises a
 * direction), which is worth a warning but not a refusal.
 */
final class SceneRoundTripCheck
{
    private static int $run = 0;

    /**
     * @param  array<string, mixed>  $data  The document handed to the generator.
     * @return array{lost: list<string>, changed: list<string>}
     */
    public static function check(array $data, string $generated, SceneTranspiler $transpiler): array
    {
        try {
            // A prefab that cannot be loaded here cannot be built either. Its
            // instance is verified as a plain entity, so that a scene which
            // already references a missing class can still be saved.
            $verifiable = $data;
            $verifiable['entities'] = self::withoutMissingPrefabs(self::entitiesOf($data, 'entities'));
            if ($verifiable['entities'] !== self::entitiesOf($data, 'entities')) {
                $data = $verifiable;
                $generated = $transpiler->fromArray($data);
            }

            $built = self::build($generated, $transpiler);
        } catch (Throwable $e) {
            return [
                'lost' => ['the generated scene does not load ('.self::firstLine($e->getMessage()).')'],
                'changed' => [],
            ];
        }

        $report = ['lost' => [], 'changed' => []];
        self::compareEntities(
            self::entitiesOf($data, 'entities'),
            self::entitiesOf($built, 'entities'),
            $report,
        );

        return $report;
    }

    /**
     * @param  list<array<string, mixed>>  $entities
     * @return list<array<string, mixed>>
     */
    private static function withoutMissingPrefabs(array $entities): array
    {
        foreach ($entities as $i => $entity) {
            if (is_string($entity['prefab'] ?? null) && ! class_exists($entity['prefab'])) {
                unset($entities[$i]['prefab']);
            }
        }

        return $entities;
    }

    /** @return array<string, mixed> */
    private static function build(string $generated, SceneTranspiler $transpiler): array
    {
        // A throwaway class name: the real one may already be declared by the
        // loaded scene, and this check runs on every save.
        $class = 'EditorRoundTrip'.getmypid().'_'.(++self::$run).'_'.bin2hex(random_bytes(4));
        $source = preg_replace('/^class \w+ extends Scene$/m', "class {$class} extends Scene", $generated, 1, $count);
        if ($source === null || $count !== 1) {
            throw new RuntimeException('no scene class in the generated source');
        }
        $namespace = preg_match('/^namespace ([^;]+);/m', $source, $m) === 1 ? $m[1].'\\' : '';

        $file = tempnam(sys_get_temp_dir(), 'scene');
        if ($file === false || file_put_contents($file, $source) === false) {
            throw new RuntimeException('could not write a temporary file to verify the scene');
        }

        HeadlessEngine::ensure();
        set_error_handler(static function (int $severity, string $message): bool {
            throw new ErrorException($message, 0, $severity);
        }, E_WARNING | E_NOTICE | E_USER_WARNING | E_RECOVERABLE_ERROR);

        try {
            require $file;
            $scene = new ($namespace.$class);
            if (! $scene instanceof Scene) {
                throw new RuntimeException('the generated class is not a scene');
            }

            return $transpiler->toArray($scene);
        } finally {
            restore_error_handler();
            unlink($file);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private static function entitiesOf(array $data, string $key): array
    {
        return array_values(array_filter(is_array($data[$key] ?? null) ? $data[$key] : [], is_array(...)));
    }

    /**
     * @param  list<array<string, mixed>>  $expected
     * @param  list<array<string, mixed>>  $actual
     * @param  array{lost: list<string>, changed: list<string>}  $report
     */
    private static function compareEntities(array $expected, array $actual, array &$report): void
    {
        foreach ($expected as $i => $entity) {
            $name = is_string($entity['name'] ?? null) ? $entity['name'] : '';
            $other = $actual[$i] ?? null;
            if ($other === null || ($other['name'] ?? '') !== $name) {
                $report['lost'][] = "entity {$name}";

                continue;
            }

            if (($entity['persistent'] ?? false) && ! ($other['persistent'] ?? false)) {
                $report['lost'][] = "{$name} · persistent";
            }
            $tags = is_array($entity['tags'] ?? null) ? $entity['tags'] : [];
            if (array_diff($tags, is_array($other['tags'] ?? null) ? $other['tags'] : []) !== []) {
                $report['lost'][] = "{$name} · tags";
            }

            self::compareComponents($name, self::entitiesOf($entity, 'components'), self::entitiesOf($other, 'components'), $report);

            // A prefab instance's children are the prefab's to build.
            if (! is_string($entity['prefab'] ?? null)) {
                self::compareEntities(self::entitiesOf($entity, 'children'), self::entitiesOf($other, 'children'), $report);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $expected
     * @param  list<array<string, mixed>>  $actual
     * @param  array{lost: list<string>, changed: list<string>}  $report
     */
    private static function compareComponents(string $entity, array $expected, array $actual, array &$report): void
    {
        foreach ($expected as $component) {
            $class = is_string($component['_class'] ?? null) ? $component['_class'] : '';
            $label = $entity.' · '.substr((string) strrchr('\\'.$class, '\\'), 1);

            $match = null;
            foreach ($actual as $key => $candidate) {
                if (($candidate['_class'] ?? null) === $class) {
                    $match = $candidate;
                    unset($actual[$key]);
                    break;
                }
            }
            if ($match === null) {
                $report['lost'][] = $label;

                continue;
            }

            $lost = [];
            $changed = [];
            $defaults = null;
            foreach ($component as $property => $value) {
                if ($property === '_class') {
                    continue;
                }
                if (! array_key_exists($property, $match)) {
                    if (! in_array($value, [null, '', [], false], true)) {
                        $lost[] = $property;
                    }

                    continue;
                }
                $result = $match[$property];
                if (self::same($value, $result)) {
                    continue;
                }

                $defaults ??= self::defaultsOf($class);
                $fellBack = array_key_exists($property, $defaults) && self::same($defaults[$property], $result);
                $shrunk = is_array($value) && (! is_array($result) || count($result) < count($value));
                if ($fellBack || $shrunk) {
                    $lost[] = $property;
                } else {
                    $changed[] = $property;
                }
            }

            if ($lost !== []) {
                $report['lost'][] = $label.' ('.implode(', ', $lost).')';
            }
            if ($changed !== []) {
                $report['changed'][] = $label.' ('.implode(', ', $changed).')';
            }
        }
    }

    /** Document value against reloaded value; JSON does not tell 1 from 1.0. */
    private static function same(mixed $expected, mixed $actual): bool
    {
        if ((is_int($expected) || is_float($expected)) && (is_int($actual) || is_float($actual))) {
            return abs($expected - $actual) <= 1e-9 * max(1.0, abs($expected));
        }

        if (is_array($expected) && is_array($actual)) {
            if (count($expected) > count($actual)) {
                return false;
            }
            // A vector may be written as [x, y, z] and comes back as {x, y, z}.
            if (array_is_list($expected) && ! array_is_list($actual)) {
                $actual = array_values($actual);
            } elseif (array_is_list($expected) && count($expected) !== count($actual)) {
                return false;
            }
            foreach ($expected as $key => $value) {
                if (! array_key_exists($key, $actual) || ! self::same($value, $actual[$key])) {
                    return false;
                }
            }

            return true;
        }

        return $expected === $actual;
    }

    /** @return array<string, mixed> */
    private static function defaultsOf(string $class): array
    {
        try {
            return (new AttributeSerializer)->toArray(new $class);
        } catch (Throwable) {
            return [];
        }
    }

    private static function firstLine(string $message): string
    {
        return strtok($message, "\n") ?: $message;
    }
}
