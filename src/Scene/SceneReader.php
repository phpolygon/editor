<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Scene;

use PHPolygon\ECS\EntityReferences;
use PHPolygon\ECS\Serializer\AttributeSerializer;
use PHPolygon\Scene\EntityDeclaration;
use PHPolygon\Scene\Scene;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\Scene\Transpiler\JsonSceneFormat;
use Throwable;

/**
 * A scene class as document data.
 *
 * The same shape as the engine's `SceneTranspiler::toArray()`, but one
 * component that cannot be serialized (a runtime component without
 * #[Serializable]) does not take the whole scene down: it is left out and
 * reported, and the caller must then never save the scene.
 */
final class SceneReader
{
    /**
     * @return array{data: array<string, mixed>, skipped: list<array{entity: string, component: string, reason: string}>}
     */
    public static function read(Scene $scene): array
    {
        $builder = new SceneBuilder;
        $scene->build($builder);

        $serializer = new AttributeSerializer;
        $skipped = [];
        // What a prefab's build() emitted comes back from the prefab reference.
        $declarations = array_values(array_filter(
            $builder->getDeclarations(),
            static fn (EntityDeclaration $declaration): bool => ! $declaration->isGeneratedByPrefab(),
        ));
        $renumber = self::renumberDocuments($declarations);
        $entities = [];
        foreach ($declarations as $declaration) {
            $entities[] = self::entity($declaration, $serializer, $skipped, $renumber);
        }

        return [
            'data' => [
                '_version' => JsonSceneFormat::VERSION,
                '_scene' => $scene::class,
                'name' => $scene->getName(),
                'config' => $serializer->toArray($scene->getConfig()),
                'systems' => $scene->getSystems(),
                'entities' => $entities,
            ],
            'skipped' => $skipped,
        ];
    }

    /**
     * A scene that loads several documents may use one source id in each, and
     * the result is one document: only then are ids renumbered, as the engine's
     * transpiler does.
     *
     * @param  list<EntityDeclaration>  $declarations
     * @return array<int, array<int, int>> document => source id => id to write
     */
    private static function renumberDocuments(array $declarations): array
    {
        $pairs = [];
        $owners = [];
        for ($i = 0; $i < count($declarations); $i++) {
            array_push($declarations, ...$declarations[$i]->getChildren());
            $document = $declarations[$i]->getDocument();
            $id = $declarations[$i]->getSourceId();
            if ($document !== null && $id !== null) {
                $pairs[] = [$document, $id];
                $owners[$id][$document] = true;
            }
        }
        if (array_filter($owners, static fn (array $documents): bool => count($documents) > 1) === []) {
            return [];
        }

        $next = max(array_column($pairs, 1));
        $renumber = [];
        $taken = [];
        foreach ($pairs as [$document, $id]) {
            $renumber[$document][$id] ??= isset($taken[$id]) ? ++$next : $id;
            $taken[$id] = true;
        }

        return $renumber;
    }

    /**
     * @param  list<array{entity: string, component: string, reason: string}>  $skipped
     * @param  array<int, array<int, int>>  $renumber
     * @return array<string, mixed>
     */
    private static function entity(
        EntityDeclaration $declaration,
        AttributeSerializer $serializer,
        array &$skipped,
        array $renumber,
    ): array {
        $document = $declaration->getDocument();
        $ids = $document === null ? [] : ($renumber[$document] ?? []);
        $components = [];
        foreach ($declaration->getPrefabAuthored() ?? $declaration->getComponents() as $component) {
            try {
                if ($ids !== [] && EntityReferences::properties($component::class) !== []) {
                    $component = clone $component;
                    EntityReferences::report(EntityReferences::remap($component, $ids, $declaration->getName()));
                }
                $components[] = $serializer->toArray($component);
            } catch (Throwable $e) {
                $skipped[] = ['entity' => $declaration->getName(), 'component' => $component::class, 'reason' => $e->getMessage()];
            }
        }

        $children = [];
        foreach ($declaration->getChildren() as $child) {
            $children[] = self::entity($child, $serializer, $skipped, $renumber);
        }

        $id = $declaration->getSourceId();

        return array_filter([
            'id' => $id === null ? null : ($ids[$id] ?? $id),
            'name' => $declaration->getName(),
            'persistent' => $declaration->isPersistent() ?: null,
            'prefab' => $declaration->getPrefabSource(),
            'tags' => $declaration->getTags() ?: null,
            'components' => $components,
            'children' => $children ?: null,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
