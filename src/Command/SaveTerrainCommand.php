<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Command;

use PHPolygon\Editor\Command\Meta\Arg;
use PHPolygon\Editor\Command\Meta\CommandInfo;
use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Support\AssetRevision;
use PHPolygon\Editor\Terrain\TerrainAssetStore;
use PHPolygon\Editor\Terrain\TerrainDocument;
use RuntimeException;

/**
 * Persist a terrain — heightmap, texture layers and scatter sets — as
 * `assets/terrains/<name>.terrain.json`.
 *
 * The whole document is sent in one call rather than the editor streaming
 * individual brush strokes: sculpting runs client-side at frame rate, and a
 * round trip per stroke would be both unusably slow and pointless, since only
 * the settled result is worth persisting.
 */
#[CommandInfo('terrain', 'Save a terrain asset (heightmap, texture layers, scatter).')]
#[Arg('name', 'string', required: true, description: 'Terrain name')]
#[Arg('version', 'int', description: 'Format version as returned by load_terrain; ignored')]
#[Arg('gridWidth', 'int', default: 129)]
#[Arg('gridDepth', 'int', default: 129)]
#[Arg('sizeX', 'number', default: 256.0)]
#[Arg('sizeZ', 'number', default: 256.0)]
#[Arg('minHeight', 'number', default: 0.0)]
#[Arg('maxHeight', 'number', default: 50.0)]
#[Arg('heights', 'string', default: '', description: 'Base64 uint16 heightmap; flat when empty')]
#[Arg('chunkSize', 'int', default: 32)]
#[Arg('materialId', 'string', default: '')]
#[Arg('layers', 'array')]
#[Arg('splat', 'string', default: '', description: 'Base64 weights, one byte per sample and layer')]
#[Arg('scatter', 'array')]
#[Arg('expectedRevision', 'string', description: 'Refuse when the file no longer has this revision (get_asset_revision)')]
class SaveTerrainCommand implements CommandInterface
{
    /** @param array<string, mixed> $args */
    public function __construct(private readonly array $args = []) {}

    public function execute(EditorContext $context): array
    {
        $name = is_string($this->args['name'] ?? null) ? $this->args['name'] : '';
        if ($name === '') {
            throw new RuntimeException("Missing 'name' argument");
        }

        $store = new TerrainAssetStore($context);
        $sanitized = $store->sanitizeName($name);

        AssetRevision::assertExpected($context, 'terrain', $sanitized, $this->args['expectedRevision'] ?? null);

        // Parsing before writing means a malformed payload is rejected instead
        // of overwriting a good asset with something that will not load back.
        $document = TerrainDocument::fromArray(
            ['name' => $sanitized] + $this->args,
            $sanitized,
        );

        $path = $store->save($sanitized, $document);

        return [
            'saved' => true,
            'revision' => AssetRevision::of($context, 'terrain', $sanitized),
            'name' => $sanitized,
            'path' => $path,
            'relativePath' => $store->relativePath($sanitized),
        ];
    }
}
