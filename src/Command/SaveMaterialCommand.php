<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Command;

use PHPolygon\Editor\Command\Meta\Arg;
use PHPolygon\Editor\Command\Meta\CommandInfo;
use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Project\ProjectAssetCache;
use PHPolygon\Editor\Support\AssetRevision;
use PHPolygon\Editor\Support\JsonFile;
use PHPolygon\Editor\Support\Path;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use RuntimeException;

/**
 * Persist a material (the editor's MaterialData shape) as a reusable asset under
 * `assets/materials/<id>.material.json`. This is the editor's own material
 * store — the engine only builds materials imperatively in a scene's PHP, so
 * before this there was no way to author and keep a material. The saved id is
 * what a MeshRenderer's materialId references; {@see GetMaterialCommand} reads
 * these files back so the viewport can render them.
 */
#[CommandInfo('material', 'Save a material asset.')]
#[Arg('material', 'object', required: true, description: 'Material data including id')]
#[Arg('expectedRevision', 'string', description: 'Refuse when the file no longer has this revision (get_asset_revision)')]
class SaveMaterialCommand implements CommandInterface
{
    public const MATERIALS_SUBDIR = 'materials';

    /** @param array<string, mixed> $args */
    public function __construct(private readonly array $args = []) {}

    public function execute(EditorContext $context): array
    {
        $material = is_array($this->args['material'] ?? null) ? $this->args['material'] : null;
        if ($material === null) {
            throw new RuntimeException("Missing 'material' argument");
        }

        $id = is_string($material['id'] ?? null) ? $material['id'] : '';
        $sanitized = preg_replace('/[^A-Za-z0-9_\-]/', '_', $id) ?? '';
        if ($sanitized === '') {
            throw new RuntimeException("Material must have a valid 'id'");
        }

        // Keep the stored id in lockstep with the filename it's addressed by.
        $material['id'] = $sanitized;

        AssetRevision::assertExpected($context, 'material', $sanitized, $this->args['expectedRevision'] ?? null);

        $dir = Path::join($context->getAssetsDir(), self::MATERIALS_SUBDIR);
        if (! is_dir($dir) && ! mkdir($dir, 0o755, true) && ! is_dir($dir)) {
            throw new RuntimeException("Failed to create materials directory: {$dir}");
        }

        $filePath = Path::join($dir, $sanitized.'.material.json');
        $relativePath = self::MATERIALS_SUBDIR.'/'.$sanitized.'.material.json';

        // A caller rarely knows every property of a material: what it does not
        // send keeps the value it has, including properties the editor has
        // never heard of. An existing file only gains a property whose value is
        // not what the material has without it.
        $original = is_file($filePath) ? (string) file_get_contents($filePath) : null;
        $onDisk = $original === null ? null : json_decode($original, true);
        if ($original !== null && ! is_array($onDisk)) {
            throw new RuntimeException("{$relativePath} is not valid JSON; it was left unchanged.");
        }
        $registered = MaterialRegistry::get($sanitized);
        $known = ProjectAssetCache::material($context->projectDir, $sanitized)
            ?? ($registered === null ? [] : ProjectAssetCache::materialToArray($sanitized, $registered));
        if ($onDisk === null) {
            $material = array_replace($known, $material);
        } else {
            $implied = array_replace(ProjectAssetCache::materialToArray($sanitized, new Material), $known);
            $material = array_replace($onDisk, array_filter(
                $material,
                static fn (mixed $value, string $key): bool => array_key_exists($key, $onDisk)
                    || ! array_key_exists($key, $implied) || $implied[$key] != $value,
                ARRAY_FILTER_USE_BOTH,
            ));
        }

        if (file_put_contents($filePath, JsonFile::encode($material, $original)) === false) {
            throw new RuntimeException("Failed to write material file: {$filePath}");
        }

        // As with meshes: the snapshot of a past build is preferred over this
        // file, so a stale entry would keep the edit from ever showing up.
        ProjectAssetCache::forget($context->projectDir, 'materials', $sanitized);

        return [
            'saved' => true,
            'revision' => AssetRevision::of($context, 'material', $sanitized),
            'id' => $sanitized,
            'path' => $filePath,
            'relativePath' => $relativePath,
        ];
    }
}
