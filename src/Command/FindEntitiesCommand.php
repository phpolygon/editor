<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Command;

use PHPolygon\Editor\Command\Meta\Arg;
use PHPolygon\Editor\Command\Meta\CommandInfo;
use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Scene\EntityLinks;
use PHPolygon\Editor\Scene\LargeScene;
use RuntimeException;

#[CommandInfo('entity', 'Names and ids of entities, by part of a name or by id. Covers the whole scene, however large.')]
#[Arg('search', 'string', default: '', description: 'Part of an entity name (case-insensitive)')]
#[Arg('ids', 'array', description: 'Only the entities going by these ids (search and limit are ignored)')]
#[Arg('limit', 'int', default: 50, description: 'Matches to return, at most 500')]
class FindEntitiesCommand implements CommandInterface
{
    /** @param array<string, mixed> $args */
    public function __construct(private readonly array $args = []) {}

    /** @return array{total: int, entities: list<array{name: string, id: ?int}>} */
    public function execute(EditorContext $context): array
    {
        $doc = $context->getActiveDocument();
        if ($doc === null) {
            throw new RuntimeException('No active scene document');
        }

        $search = mb_strtolower((string) ($this->args['search'] ?? ''));
        $wanted = is_array($this->args['ids'] ?? null) ? array_flip(array_filter($this->args['ids'], 'is_int')) : null;
        $limit = max(1, min(LargeScene::PAGE, (int) ($this->args['limit'] ?? 50)));
        $ids = EntityLinks::idsByName($doc->getEntities());

        $exact = [];
        $matches = [];
        $total = 0;
        foreach (EntityLinks::flatten($doc->getEntities()) as $node) {
            $name = is_string($node['name'] ?? null) ? $node['name'] : '';
            $id = $ids[$name] ?? null;
            if ($wanted !== null ? ($id === null || ! isset($wanted[$id])) : ($search !== '' && ! str_contains(mb_strtolower($name), $search))) {
                continue;
            }
            $total++;
            // The entity named exactly so is never pushed out by longer names.
            if ($wanted === null && mb_strtolower($name) === $search) {
                $exact[] = ['name' => $name, 'id' => $id];
            } elseif ($wanted !== null || count($matches) < $limit) {
                $matches[] = ['name' => $name, 'id' => $id];
            }
        }
        $found = [...$exact, ...$matches];

        return ['total' => $total, 'entities' => $wanted !== null ? $found : array_slice($found, 0, $limit)];
    }
}
