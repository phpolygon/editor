<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Project;

use PHPolygon\Editor\Support\Path;
use RuntimeException;

/**
 * Turns a file the user picked into an asset reference the game can resolve: a path relative to
 * the project's assets folder. A file from elsewhere is copied into the folder for its type.
 */
final class AssetImporter
{
    /** Extension => assets subfolder. Other types need their own import step (meshes) or are unknown. */
    private const FOLDERS = [
        'png' => 'textures', 'jpg' => 'textures', 'jpeg' => 'textures', 'bmp' => 'textures', 'tga' => 'textures',
        'wav' => 'audio', 'ogg' => 'audio', 'mp3' => 'audio', 'flac' => 'audio',
    ];

    /**
     * @return array{path: string, copied: bool} path is relative to $assetsDir, with forward slashes
     *
     * @throws RuntimeException if the file cannot be referenced; the message is meant for the user
     */
    public function reference(string $assetsDir, string $file): array
    {
        $inside = $this->relativeTo($assetsDir, $file);
        if ($inside !== null) {
            return ['path' => $inside, 'copied' => false];
        }

        $name = basename(Path::normalize($file));
        if (! is_file($file)) {
            throw new RuntimeException("File not found: {$name}");
        }

        $folder = self::FOLDERS[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? null;
        if ($folder === null) {
            throw new RuntimeException("{$name} is outside the assets folder and its type cannot be imported automatically. Copy it into the project's assets folder first, then select it.");
        }

        $targetDir = Path::join($assetsDir, $folder);
        if (! is_dir($targetDir) && ! @mkdir($targetDir, 0775, true) && ! is_dir($targetDir)) {
            throw new RuntimeException("Could not create the assets folder {$folder}.");
        }

        // Same file name rule as the save commands for textures and audio.
        $stem = preg_replace('/[^A-Za-z0-9_\-]/', '_', pathinfo($name, PATHINFO_FILENAME)) ?? '';
        $extension = pathinfo($name, PATHINFO_EXTENSION);

        // The first name that is free, or already holds exactly this file.
        for ($number = 1; ; $number++) {
            $candidate = $stem.($number === 1 ? '' : "-{$number}").'.'.$extension;
            $target = Path::join($targetDir, $candidate);

            if (! file_exists($target)) {
                if (! @copy($file, $target)) {
                    throw new RuntimeException("Could not copy {$name} into the assets folder.");
                }

                return ['path' => "{$folder}/{$candidate}", 'copied' => true];
            }

            if (is_file($target) && hash_file('sha256', $target) === hash_file('sha256', $file)) {
                return ['path' => "{$folder}/{$candidate}", 'copied' => false];
            }
        }
    }

    /** The portable path of $file below $assetsDir, or null if it lies elsewhere. */
    private function relativeTo(string $assetsDir, string $file): ?string
    {
        $root = rtrim(Path::normalize(realpath($assetsDir) ?: $assetsDir), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        $path = Path::normalize(realpath($file) ?: $file);

        // Windows paths are case-insensitive, and dialogs do not always report the case on disk.
        $inside = PHP_OS_FAMILY === 'Windows'
            ? strncasecmp($path, $root, strlen($root)) === 0
            : str_starts_with($path, $root);

        return $inside ? Path::toPortable(substr($path, strlen($root))) : null;
    }
}
