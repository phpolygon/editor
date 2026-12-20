<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Support;

use PHPolygon\Editor\EditorContext;
use RuntimeException;

/**
 * What a tool workspace's asset looks like on disk. A workspace keeps its open
 * document in the page only, so it remembers the revision it loaded or wrote and
 * passes it back when saving: a file somebody else changed in between is not
 * overwritten.
 */
final class AssetRevision
{
    /**
     * The revision of an asset that has no file. Not an empty string: the HTTP
     * middleware turns that into null, which would skip the check.
     */
    public const ABSENT = 'absent';

    /** The files of one asset, by kind. */
    private const FILES = [
        'mesh' => ['meshes', ['.mesh.json']],
        'material' => ['materials', ['.material.json']],
        'shader' => ['shaders', ['.vert.glsl', '.frag.glsl', '.shader.json']],
        'terrain' => ['terrains', ['.terrain.json']],
        'audio' => ['audio', ['.wav']],
        'texture' => ['textures', ['.png']],
    ];

    /** The file name (without extension) a save command derives from a name. */
    public static function fileName(string $name): string
    {
        return preg_replace('/[^A-Za-z0-9_\-]/', '_', $name) ?? '';
    }

    public static function of(EditorContext $context, string $kind, string $name): string
    {
        [$subdir, $extensions] = self::FILES[$kind]
            ?? throw new RuntimeException("Unknown asset kind: {$kind}");

        $hashes = [];
        foreach ($extensions as $extension) {
            $path = Path::join($context->getAssetsDir(), $subdir, self::fileName($name).$extension);
            clearstatcache(true, $path);
            $hashes[] = is_file($path) ? (string) md5_file($path) : '';
        }

        return implode('', $hashes) === '' ? self::ABSENT : md5(implode('|', $hashes));
    }

    /**
     * @param  mixed  $expected  the `expectedRevision` argument; anything but a string means no check
     *
     * @throws AssetConflict
     */
    public static function assertExpected(EditorContext $context, string $kind, string $name, mixed $expected): void
    {
        if (! is_string($expected)) {
            return;
        }
        $actual = self::of($context, $kind, $name);
        if ($actual === $expected) {
            return;
        }

        $label = "The {$kind} \"".self::fileName($name).'"';

        throw new AssetConflict(match (true) {
            $expected === self::ABSENT => "{$label} already exists. Nothing was written.",
            $actual === self::ABSENT => "{$label} was deleted outside this editor view. Nothing was written.",
            default => "{$label} was changed outside this editor view. Nothing was written.",
        });
    }
}
