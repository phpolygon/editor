<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Command;

use PHPolygon\Editor\Command\Meta\Arg;
use PHPolygon\Editor\Command\Meta\CommandInfo;
use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Scene\EntityFormatter;
use PHPolygon\Editor\Scene\LargeScene;
use RuntimeException;

#[CommandInfo('entity', 'A page of the entities of the active scene, optionally filtered. For scenes too large to read at once.')]
#[Arg('search', 'string', default: '', description: 'Part of an entity name, component class or prefab class (case-insensitive)')]
#[Arg('name', 'string', description: 'Only the entity named exactly so')]
#[Arg('offset', 'int', default: 0, description: 'Matches to skip')]
#[Arg('limit', 'int', default: 100, description: 'Matches to return, at most 500')]
class GetEntitiesCommand implements CommandInterface
{
    /** @param array<string, mixed> $args */
    public function __construct(private readonly array $args = []) {}

    /** @return array{total: int, offset: int, entities: list<array<string, mixed>>} */
    public function execute(EditorContext $context): array
    {
        $doc = $context->getActiveDocument();
        if ($doc === null) {
            throw new RuntimeException('No active scene document');
        }

        $search = strtolower((string) ($this->args['search'] ?? ''));
        $name = is_string($this->args['name'] ?? null) ? $this->args['name'] : null;
        $offset = max(0, (int) ($this->args['offset'] ?? 0));
        $limit = max(1, min(LargeScene::PAGE, (int) ($this->args['limit'] ?? 100)));

        $total = 0;
        $page = [];
        $walk = function (array $entities, ?string $parent) use (&$walk, &$total, &$page, $search, $name, $offset, $limit): void {
            foreach ($entities as $entity) {
                if (($name === null || ($entity['name'] ?? null) === $name) && ($search === '' || $this->matches($entity, $search))) {
                    if ($total >= $offset && count($page) < $limit) {
                        // Each entity on its own: its children are matches of their own.
                        $children = count($entity['children'] ?? []);
                        unset($entity['children']);
                        $page[] = $entity + ['parent' => $parent, 'childCount' => $children];
                    }
                    $total++;
                }
            }
            foreach ($entities as $entity) {
                if (! empty($entity['children'])) {
                    $walk($entity['children'], $entity['name'] ?? null);
                }
            }
        };
        $walk($doc->getEntities(), null);

        return ['total' => $total, 'offset' => $offset, 'entities' => EntityFormatter::nestComponents($page)];
    }

    /** @param  array<string, mixed>  $entity */
    private function matches(array $entity, string $search): bool
    {
        if (str_contains(strtolower(($entity['name'] ?? '').' '.($entity['prefab'] ?? '')), $search)) {
            return true;
        }
        foreach ($entity['components'] ?? [] as $component) {
            if (str_contains(strtolower((string) ($component['_class'] ?? '')), $search)) {
                return true;
            }
        }

        return false;
    }
}
