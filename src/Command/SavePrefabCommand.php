<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Command;

use PHPolygon\Component\Transform2D;
use PHPolygon\Component\Transform3D;
use PHPolygon\Editor\Command\Meta\Arg;
use PHPolygon\Editor\Command\Meta\CommandInfo;
use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Scene\EntityLinks;
use RuntimeException;

#[CommandInfo('prefab', 'Save an entity subtree as a JSON prefab.')]
#[Arg('entityName', 'string', required: true)]
#[Arg('prefabName', 'string', description: 'Defaults to the entity name')]
class SavePrefabCommand implements CommandInterface
{
    private const PREFABS_SUBDIR = 'prefabs';

    /** @param array<string, mixed> $args */
    public function __construct(private readonly array $args = []) {}

    public function execute(EditorContext $context): array
    {
        $doc = $context->getActiveDocument();
        if ($doc === null) {
            throw new RuntimeException('No active scene document');
        }

        $entityName = is_string($this->args['entityName'] ?? null) ? $this->args['entityName'] : '';
        if ($entityName === '') {
            throw new RuntimeException("Missing 'entityName' argument");
        }

        $entity = $doc->getEntity($entityName);
        if ($entity === null) {
            throw new RuntimeException("Entity not found: {$entityName}");
        }
        $doc->assertComplete($entityName);

        $prefabName = is_string($this->args['prefabName'] ?? null) && $this->args['prefabName'] !== ''
            ? $this->args['prefabName']
            : $entityName;

        $sanitized = $this->sanitizeFilename($prefabName);
        if ($sanitized === '') {
            throw new RuntimeException("Invalid prefab name: {$prefabName}");
        }

        $prefabsDir = $context->getAssetsDir().DIRECTORY_SEPARATOR.self::PREFABS_SUBDIR;
        if (! is_dir($prefabsDir) && ! mkdir($prefabsDir, 0o755, true) && ! is_dir($prefabsDir)) {
            throw new RuntimeException("Failed to create prefabs directory: {$prefabsDir}");
        }

        $filePath = $prefabsDir.DIRECTORY_SEPARATOR.$sanitized.'.prefab.json';
        $relativePath = self::PREFABS_SUBDIR.'/'.$sanitized.'.prefab.json';

        [$root, $unresolved] = $this->selfContained($this->stripTransientFields($entity), $doc->getEntities());
        $payload = [
            'name' => $sanitized,
            'root' => $root,
        ];

        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new RuntimeException('Failed to encode prefab as JSON');
        }
        if (file_put_contents($filePath, $json) === false) {
            throw new RuntimeException("Failed to write prefab file: {$filePath}");
        }

        return [
            'saved' => true,
            'name' => $sanitized,
            'path' => $filePath,
            'relativePath' => $relativePath,
            'unresolvedReferences' => $unresolved,
        ];
    }

    /**
     * A prefab can only refer to its own entities, like the engine's
     * PrefabExporter: references leaving the subtree are cleared and reported,
     * and only referenced entities keep an `id`.
     *
     * @param  array<string, mixed>  $root
     * @param  list<array<string, mixed>>  $document
     * @return array{array<string, mixed>, list<array{entity: string, component: string, property: string, target: ?string}>}
     */
    private function selfContained(array $root, array $document): array
    {
        // The hierarchy is the nesting; its ids are not references to keep.
        $strip = function (array $node) use (&$strip): array {
            foreach (is_array($node['components'] ?? null) ? $node['components'] : [] as $i => $component) {
                if (in_array($component['_class'] ?? null, [Transform2D::class, Transform3D::class], true)) {
                    unset($node['components'][$i]['parentEntityId'], $node['components'][$i]['childEntityIds']);
                }
            }
            if (is_array($node['children'] ?? null)) {
                $node['children'] = array_map($strip, $node['children']);
            }

            return $node;
        };
        $root = $strip($root);

        $ids = EntityLinks::idsByName($document);
        $inside = [];
        foreach (EntityLinks::flatten([$root]) as $node) {
            $name = is_string($node['name'] ?? null) ? $node['name'] : '';
            if (isset($ids[$name])) {
                $inside[$ids[$name]] = true;
            }
        }
        $names = array_flip($ids);

        $unresolved = [];
        $root = EntityLinks::mapEntities(
            [$root],
            static function (int $id, string $entity, string $component, string $property) use ($inside, $names, &$unresolved): ?int {
                if (isset($inside[$id])) {
                    return $id;
                }
                $target = isset($names[$id]) ? (string) $names[$id] : null;
                $unresolved[] = compact('entity', 'component', 'property', 'target');

                return null;
            },
        )[0];

        $referenced = EntityLinks::referenced([$root]);
        $keep = function (array $node) use (&$keep, $ids, $referenced): array {
            $id = $ids[is_string($node['name'] ?? null) ? $node['name'] : ''] ?? null;
            unset($node['id']);
            if ($id !== null && isset($referenced[$id])) {
                $node = ['id' => $id] + $node;
            }
            if (is_array($node['children'] ?? null)) {
                $node['children'] = array_map($keep, $node['children']);
            }

            return $node;
        };

        return [$keep($root), $unresolved];
    }

    private function sanitizeFilename(string $name): string
    {
        return preg_replace('/[^A-Za-z0-9_\-]/', '_', $name) ?? '';
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return array<string, mixed>
     */
    private function stripTransientFields(array $entity): array
    {
        unset($entity['expanded']);
        if (isset($entity['children']) && is_array($entity['children'])) {
            /** @var list<array<string, mixed>> $children */
            $children = $entity['children'];
            $entity['children'] = array_map(fn (array $c) => $this->stripTransientFields($c), $children);
        }

        return $entity;
    }
}
