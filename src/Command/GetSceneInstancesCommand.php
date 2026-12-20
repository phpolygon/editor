<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Command;

use PHPolygon\Editor\Command\Meta\CommandInfo;
use PHPolygon\Editor\EditorContext;
use RuntimeException;

/**
 * Everything a viewport needs to draw a large scene: one group per mesh and
 * material, with the world transforms packed as little-endian float32
 * (position xyz, rotation xyzw, scale xyz per instance), base64 encoded.
 */
#[CommandInfo('scene', 'Mesh placements of the active scene, packed per mesh and material (for drawing large scenes).')]
class GetSceneInstancesCommand implements CommandInterface
{
    /** @param array<string, mixed> $args */
    public function __construct(array $args = []) {}

    /** @return array{groups: list<array{meshId: string, materialId: string, count: int, transforms: string}>} */
    public function execute(EditorContext $context): array
    {
        $doc = $context->getActiveDocument();
        if ($doc === null) {
            throw new RuntimeException('No active scene document');
        }

        $groups = [];
        $this->collect($doc->getEntities(), [0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 1.0, 1.0, 1.0, 1.0], $groups);

        $result = [];
        foreach ($groups as $key => $packed) {
            [$meshId, $materialId] = explode("\0", (string) $key);
            $result[] = [
                'meshId' => $meshId,
                'materialId' => $materialId,
                'count' => intdiv(strlen($packed), 40),
                'transforms' => base64_encode($packed),
            ];
        }

        return ['groups' => $result];
    }

    /**
     * @param  list<array<string, mixed>>  $entities
     * @param  list<float>  $parent  world position, rotation, scale
     * @param  array<string, string>  $groups
     */
    private function collect(array $entities, array $parent, array &$groups): void
    {
        foreach ($entities as $entity) {
            $transform = null;
            $mesh = null;
            foreach ($entity['components'] ?? [] as $component) {
                $class = (string) ($component['_class'] ?? '');
                if (str_ends_with($class, '\\Transform3D')) {
                    $transform = $component;
                } elseif (str_ends_with($class, '\\MeshRenderer')) {
                    $mesh = $component;
                }
            }

            $world = $transform === null ? $parent : $this->compose($parent, $transform);
            if (is_string($mesh['meshId'] ?? null) && $mesh['meshId'] !== '') {
                $key = $mesh['meshId']."\0".(string) ($mesh['materialId'] ?? '');
                $groups[$key] = ($groups[$key] ?? '').pack('g10', ...$world);
            }
            if (! empty($entity['children'])) {
                $this->collect($entity['children'], $world, $groups);
            }
        }
    }

    /**
     * @param  list<float>  $parent
     * @param  array<string, mixed>  $local
     * @return list<float>
     */
    private function compose(array $parent, array $local): array
    {
        [$px, $py, $pz, $qx, $qy, $qz, $qw, $sx, $sy, $sz] = $parent;
        $p = $local['position'] ?? [];
        $r = $local['rotation'] ?? [];
        $s = $local['scale'] ?? [];

        // Parent rotation applied to the parent-scaled local position.
        $x = ($p['x'] ?? 0) * $sx;
        $y = ($p['y'] ?? 0) * $sy;
        $z = ($p['z'] ?? 0) * $sz;
        $tx = 2 * ($qy * $z - $qz * $y);
        $ty = 2 * ($qz * $x - $qx * $z);
        $tz = 2 * ($qx * $y - $qy * $x);

        $rx = $r['x'] ?? 0;
        $ry = $r['y'] ?? 0;
        $rz = $r['z'] ?? 0;
        $rw = $r['w'] ?? 1;

        return [
            $px + $x + $qw * $tx + $qy * $tz - $qz * $ty,
            $py + $y + $qw * $ty + $qz * $tx - $qx * $tz,
            $pz + $z + $qw * $tz + $qx * $ty - $qy * $tx,
            $qw * $rx + $qx * $rw + $qy * $rz - $qz * $ry,
            $qw * $ry - $qx * $rz + $qy * $rw + $qz * $rx,
            $qw * $rz + $qx * $ry - $qy * $rx + $qz * $rw,
            $qw * $rw - $qx * $rx - $qy * $ry - $qz * $rz,
            $sx * ($s['x'] ?? 1),
            $sy * ($s['y'] ?? 1),
            $sz * ($s['z'] ?? 1),
        ];
    }
}
