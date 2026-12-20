<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Scene;

use PHPolygon\Scene\EntityDeclaration;

/**
 * What the entity references of a subtree become in the `build()` generated from
 * it: those between its own entities are expressed as a document of the prefab,
 * those leaving it are cleared and reported, since the ids of the scene would
 * bind to whatever carries them at runtime.
 */
final class PrefabReferences
{
    private const TRANSFORMS = [
        'PHPolygon\\Component\\Transform2D',
        'PHPolygon\\Component\\Transform3D',
    ];

    /**
     * Whether the engine resolves references from and to the entity `build()`
     * returns. Older ones hand it over to the placing document, where only its
     * parts can still refer to each other.
     *
     * The generated class runs in the game, so the project's installed engine
     * answers; the editor's own one only for a project without one.
     */
    public static function reachesRoot(string $projectDir): bool
    {
        $installed = $projectDir.'/vendor/phpolygon/phpolygon/src/Scene/EntityDeclaration.php';

        return is_file($installed)
            ? str_contains((string) file_get_contents($installed), 'function getPrefabSourceId')
            : method_exists(EntityDeclaration::class, 'getPrefabSourceId');
    }

    /**
     * @param  list<array<string, mixed>>  $document  every entity of the open document
     * @param  array<string, mixed>  $root  the subtree the prefab is made from
     * @return array{0: array<string, mixed>, 1: list<array{entity: string, component: string, property: string}>}
     *                                                                                                             the subtree with `_sourceId` on every
     *                                                                                                             entity referred to, and what was cleared
     */
    public static function prepare(array $document, array $root, bool $reachesRoot): array
    {
        // Over the whole document: `entity_<n>` names and ids claimed twice only show there.
        $ids = EntityLinks::idsByName($document);
        $inside = [];
        foreach (EntityLinks::flatten([$root]) as $node) {
            $id = $ids[$node['name'] ?? ''] ?? null;
            if ($id !== null) {
                $inside[$id] = true;
            }
        }
        $rootName = (string) ($root['name'] ?? '');
        $rootId = $ids[$rootName] ?? null;
        $root = self::dropNesting($root, $inside);

        $unresolved = [];
        $used = [];
        $root = EntityLinks::mapEntities(
            [$root],
            static function (int $id, string $entity, string $component, string $property) use (
                &$unresolved, &$used, $inside, $rootName, $rootId, $reachesRoot
            ): ?int {
                if (isset($inside[$id]) && ($reachesRoot || ($id !== $rootId && $entity !== $rootName))) {
                    $used[$id] = true;

                    return $id;
                }
                $unresolved[] = compact('entity', 'component', 'property');

                return null;
            },
        )[0];

        return [self::mark($root, $ids, $used), $unresolved];
    }

    /**
     * Parent and child links of transforms within the subtree are what the
     * nesting of `build()` sets up by itself.
     *
     * @param  array<string, mixed>  $node
     * @param  array<int, true>  $inside
     * @return array<string, mixed>
     */
    private static function dropNesting(array $node, array $inside): array
    {
        foreach (is_array($node['components'] ?? null) ? $node['components'] : [] as $i => $component) {
            if (! in_array($component['_class'] ?? null, self::TRANSFORMS, true)) {
                continue;
            }
            if (isset($inside[$component['parentEntityId'] ?? 0])) {
                unset($component['parentEntityId']);
            }
            if (is_array($component['childEntityIds'] ?? null)) {
                $component['childEntityIds'] = array_values(array_filter(
                    $component['childEntityIds'],
                    static fn (mixed $id): bool => ! is_int($id) || ! isset($inside[$id]),
                ));
            }
            $node['components'][$i] = $component;
        }
        foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $i => $child) {
            $node['children'][$i] = self::dropNesting($child, $inside);
        }

        return $node;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, int>  $ids
     * @param  array<int, true>  $used
     * @return array<string, mixed>
     */
    private static function mark(array $node, array $ids, array $used): array
    {
        $id = $ids[$node['name'] ?? ''] ?? null;
        if ($id !== null && isset($used[$id])) {
            $node['_sourceId'] = $id;
        }
        foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $i => $child) {
            $node['children'][$i] = self::mark($child, $ids, $used);
        }

        return $node;
    }
}
