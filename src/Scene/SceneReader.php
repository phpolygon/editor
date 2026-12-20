<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Scene;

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
        $entities = [];
        foreach ($builder->getDeclarations() as $declaration) {
            // What a prefab's build() emitted comes back from the prefab reference.
            if (! $declaration->isGeneratedByPrefab()) {
                $entities[] = self::entity($declaration, $serializer, $skipped);
            }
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
     * @param  list<array{entity: string, component: string, reason: string}>  $skipped
     * @return array<string, mixed>
     */
    private static function entity(EntityDeclaration $declaration, AttributeSerializer $serializer, array &$skipped): array
    {
        $components = [];
        foreach ($declaration->getPrefabAuthored() ?? $declaration->getComponents() as $component) {
            try {
                $components[] = $serializer->toArray($component);
            } catch (Throwable $e) {
                $skipped[] = ['entity' => $declaration->getName(), 'component' => $component::class, 'reason' => $e->getMessage()];
            }
        }

        $children = [];
        foreach ($declaration->getChildren() as $child) {
            $children[] = self::entity($child, $serializer, $skipped);
        }

        return array_filter([
            'name' => $declaration->getName(),
            'persistent' => $declaration->isPersistent() ?: null,
            'prefab' => $declaration->getPrefabSource(),
            'tags' => $declaration->getTags() ?: null,
            'components' => $components,
            'children' => $children ?: null,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
