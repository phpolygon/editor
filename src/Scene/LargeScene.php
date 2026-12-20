<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Scene;

/**
 * A whole game world holds 100,000 entities and more: tens of megabytes of JSON
 * that neither a browser nor an assistant can take in at once. Above
 * {@see LIMIT} only a page of the entity tree is handed out; the rest is reached
 * with `get_entities`, and drawn from `get_scene_instances`.
 */
final class LargeScene
{
    public const LIMIT = 20000;

    public const PAGE = 500;

    /** @param  list<array<string, mixed>>  $entities */
    public static function count(array $entities): int
    {
        $count = 0;
        foreach ($entities as $entity) {
            $count += 1 + (empty($entity['children']) ? 0 : self::count($entity['children']));
        }

        return $count;
    }

    /**
     * The `entities` of a response: all of them, or the first page with the
     * totals when there are too many.
     *
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>  $entities  flat component shape
     * @return array<string, mixed>
     */
    public static function entities(array $data, array $entities): array
    {
        $count = self::count($entities);
        if ($count > self::LIMIT) {
            $data['truncated'] = true;
            $data['entityCount'] = $count;
            $entities = array_slice($entities, 0, self::PAGE);
        }
        $data['entities'] = EntityFormatter::nestComponents($entities);

        return $data;
    }
}
