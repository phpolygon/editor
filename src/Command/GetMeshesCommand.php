<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Command;

use PHPolygon\Editor\Command\Meta\Arg;
use PHPolygon\Editor\Command\Meta\CommandInfo;
use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Project\ProjectAssetCache;
use PHPolygon\Editor\Project\RawMeshAssets;
use PHPolygon\Geometry\MeshRegistry;

/**
 * Return EVERY mesh (live registry + per-project cache snapshot) in one response,
 * so the viewport can preload all geometry with a single request instead of one
 * get_mesh per unique mesh. The dev server is single-threaded, so N per-mesh
 * round-trips serialise into seconds of latency for a big scene; this collapses
 * them to one.
 */
#[CommandInfo('mesh', 'Geometry of all meshes (large response).')]
#[Arg('ids', 'array', default: null, description: 'Only these mesh ids')]
#[Arg('encoding', 'string', default: 'json', description: '"base64" packs vertices, normals and uvs as float32 and indices as uint32, little-endian')]
class GetMeshesCommand implements CommandInterface
{
    /** @param array<string, mixed> $args */
    public function __construct(private readonly array $args = []) {}

    /** @return array{meshes: list<array<string, mixed>>} */
    public function execute(EditorContext $context): array
    {
        $ids = is_array($this->args['ids'] ?? null)
            ? array_values(array_filter($this->args['ids'], is_string(...)))
            : null;
        $byId = $ids === null ? $this->all($context) : $this->some($context, $ids);

        if (($this->args['encoding'] ?? null) === 'base64') {
            $byId = array_map(self::packed(...), $byId);
        }

        return ['meshes' => array_values($byId)];
    }

    /** @return array<string, array<string, mixed>> */
    private function all(EditorContext $context): array
    {
        $byId = [];

        // Lowest priority: raw meshes authored/imported on disk (durable across
        // sessions, but overridden by a fresher cache snapshot or live build).
        foreach (RawMeshAssets::all($context->getAssetsDir()) as $id => $mesh) {
            $byId[$id] = $mesh;
        }

        foreach (ProjectAssetCache::allMeshes($context->projectDir) as $mesh) {
            $id = $mesh['id'] ?? null;
            if (is_string($id)) {
                $byId[$id] = $mesh;
            }
        }

        // A scene just built in-process wins over the on-disk snapshot.
        foreach (MeshRegistry::ids() as $id) {
            $mesh = MeshRegistry::get($id);
            if ($mesh !== null) {
                $byId[$id] = ProjectAssetCache::meshToArray($id, $mesh, MeshRegistry::version($id));
            }
        }

        return $byId;
    }

    /**
     * The same precedence, reading only the meshes asked for: a game's cache
     * holds thousands.
     *
     * @param  list<string>  $ids
     * @return array<string, array<string, mixed>>
     */
    private function some(EditorContext $context, array $ids): array
    {
        $byId = [];
        $raw = null;
        foreach ($ids as $id) {
            $live = MeshRegistry::get($id);
            $mesh = $live !== null
                ? ProjectAssetCache::meshToArray($id, $live, MeshRegistry::version($id))
                : ProjectAssetCache::mesh($context->projectDir, $id)
                    ?? ($raw ??= RawMeshAssets::all($context->getAssetsDir()))[$id] ?? null;
            if ($mesh !== null) {
                $byId[$id] = $mesh;
            }
        }

        return $byId;
    }

    /**
     * @param  array<string, mixed>  $mesh
     * @return array<string, mixed>
     */
    private static function packed(array $mesh): array
    {
        foreach (['vertices' => 'g*', 'normals' => 'g*', 'uvs' => 'g*', 'indices' => 'V*'] as $key => $format) {
            if (is_array($mesh[$key] ?? null)) {
                $packed = '';
                // In chunks: a large mesh has more values than a call takes arguments.
                foreach (array_chunk($mesh[$key], 4096) as $chunk) {
                    $packed .= pack($format, ...$chunk);
                }
                $mesh[$key] = base64_encode($packed);
            }
        }

        return $mesh;
    }
}
