<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Scene;

use Closure;
use PHPolygon\ECS\Attribute\EntityRef;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\EntityReferences;
use ReflectionNamedType;
use ReflectionProperty;

/**
 * Entity references in document shape: the serialized counterpart of the
 * engine's {@see EntityReferences}, which works on component objects.
 *
 * A component property marked #[EntityRef] holds the `id` of an entity of the
 * same document. 0 and null mean "no entity".
 *
 * A "node" is an entity of the document: `{id?, name, components, children?}`.
 */
final class EntityLinks
{
    /** @var array<string, array<string, array{positional: bool, nullable: bool}>> */
    private static array $fields = [];

    /**
     * The reference properties of a component class, by serialized key.
     *
     * @return array<string, array{positional: bool, nullable: bool}>
     */
    public static function fields(string $componentClass): array
    {
        if (isset(self::$fields[$componentClass])) {
            return self::$fields[$componentClass];
        }
        if (! class_exists($componentClass)) {
            return [];
        }

        $fields = [];
        foreach (EntityReferences::properties($componentClass) as [$property, $ref]) {
            $fields[self::key($property)] = ['positional' => $ref->positional, 'nullable' => self::nullable($property)];
        }

        return self::$fields[$componentClass] = $fields;
    }

    /**
     * Pass every id a serialized component refers to through $map; a reference
     * mapped to null is cleared the way the engine clears an unresolved one.
     *
     * @param  array<string, mixed>  $component
     * @param  Closure(int, string): ?int  $map  id and property => new id
     * @return array<string, mixed>
     */
    public static function mapComponent(array $component, Closure $map): array
    {
        $class = is_string($component['_class'] ?? null) ? $component['_class'] : '';
        foreach (self::fields($class) as $key => $field) {
            $value = $component[$key] ?? null;
            if (is_int($value) && $value !== 0) {
                $component[$key] = $map($value, $key) ?? ($field['nullable'] ? null : 0);
            } elseif (is_array($value)) {
                $result = [];
                foreach ($value as $index => $id) {
                    if (! is_int($id) || $id === 0) {
                        $result[$index] = $id;

                        continue;
                    }
                    $new = $map($id, $key);
                    if ($new !== null) {
                        $result[$index] = $new;
                    } elseif ($field['positional']) {
                        $result[$index] = 0;
                    }
                }
                $component[$key] = array_is_list($value) ? array_values($result) : $result;
            }
        }

        return $component;
    }

    /**
     * {@see mapComponent()} over every component of the entities and their descendants.
     *
     * @param  array<array-key, mixed>  $entities
     * @param  Closure(int, string, string, string): ?int  $map  id, entity name, component class, property => new id
     * @return list<array<string, mixed>>
     */
    public static function mapEntities(array $entities, Closure $map): array
    {
        $result = [];
        foreach ($entities as $entity) {
            if (! is_array($entity)) {
                continue;
            }
            $name = is_string($entity['name'] ?? null) ? $entity['name'] : '';
            if (is_array($entity['components'] ?? null)) {
                foreach ($entity['components'] as $i => $component) {
                    if (! is_array($component)) {
                        continue;
                    }
                    $class = is_string($component['_class'] ?? null) ? $component['_class'] : '';
                    $entity['components'][$i] = self::mapComponent(
                        $component,
                        static fn (int $id, string $property): ?int => $map($id, $name, $class, $property),
                    );
                }
            }
            if (is_array($entity['children'] ?? null)) {
                $entity['children'] = self::mapEntities($entity['children'], $map);
            }
            $result[] = $entity;
        }

        return $result;
    }

    /**
     * Every entity and descendant, parents first.
     *
     * @param  array<array-key, mixed>  $entities
     * @return list<array<string, mixed>>
     */
    public static function flatten(array $entities): array
    {
        $nodes = [];
        foreach ($entities as $entity) {
            if (! is_array($entity)) {
                continue;
            }
            $nodes[] = $entity;
            if (is_array($entity['children'] ?? null)) {
                array_push($nodes, ...self::flatten($entity['children']));
            }
        }

        return $nodes;
    }

    /**
     * The id each entity goes by (see {@see EntityReferences::documentIds()}),
     * by entity name. Entities without one are left out.
     *
     * @param  array<array-key, mixed>  $entities
     * @return array<string, int>
     */
    public static function idsByName(array $entities): array
    {
        $nodes = self::flatten($entities);
        $result = [];
        foreach (EntityReferences::documentIds($nodes) as $i => $id) {
            $name = $nodes[$i]['name'] ?? null;
            if ($id !== null && is_string($name)) {
                $result[$name] = $id;
            }
        }

        return $result;
    }

    /**
     * Every id a component of these entities refers to.
     *
     * @param  array<array-key, mixed>  $entities
     * @return array<int, true>
     */
    public static function referenced(array $entities): array
    {
        $referenced = [];
        self::mapEntities($entities, static function (int $id) use (&$referenced): int {
            $referenced[$id] = true;

            return $id;
        });

        return $referenced;
    }

    /**
     * The highest id in use. Anything above it is free: no entity goes by it
     * and no reference, dangling ones included, waits for it.
     *
     * @param  array<array-key, mixed>  $entities
     */
    public static function highestId(array $entities): int
    {
        return max([0, ...array_values(self::idsByName($entities)), ...array_keys(self::referenced($entities))]);
    }

    private static function key(ReflectionProperty $property): string
    {
        $attributes = $property->getAttributes(Property::class);

        return ($attributes === [] ? null : $attributes[0]->newInstance()->name) ?? $property->getName();
    }

    private static function nullable(ReflectionProperty $property): bool
    {
        $type = $property->getType();

        return ! $type instanceof ReflectionNamedType || $type->allowsNull();
    }
}
