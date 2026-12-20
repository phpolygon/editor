<?php

namespace App\Services;

use PHPolygon\Editor\Scene\LargeScene;

/**
 * Keeps the active scene document between web requests.
 *
 * The session is read and written by every request, the ones for a single
 * asset file included. A large world in it costs each of them seconds, so it
 * gets a file of its own that only commands touching the scene read.
 */
final class SessionDocument
{
    private const KEY = 'editor_active_document';

    /** @return array<string, mixed>|null */
    public function load(): ?array
    {
        $stored = session(self::KEY);
        if (is_string($file = $stored['file'] ?? null)) {
            $content = @file_get_contents($file);
            $stored = $content === false ? null : unserialize($content, ['allowed_classes' => false]);
        }

        return is_array($stored) ? $stored : null;
    }

    /** @param  array<string, mixed>|null  $state */
    public function store(?array $state): void
    {
        $file = storage_path('framework/editor-documents/'.session()->getId());
        // An array session lives in this process anyway.
        if ($state === null || config('session.driver') === 'array' || LargeScene::count($state['data']['entities'] ?? []) <= LargeScene::LIMIT) {
            if (is_file($file)) {
                @unlink($file);
            }
            $state === null ? session()->forget(self::KEY) : session([self::KEY => $state]);

            return;
        }

        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        // Files of sessions that ended long ago; each can be hundreds of MB.
        foreach (glob(dirname($file).'/*') ?: [] as $other) {
            if ($other !== $file && filemtime($other) < time() - 86400) {
                @unlink($other);
            }
        }
        file_put_contents($file, serialize($state), LOCK_EX);
        session([self::KEY => ['file' => $file]]);
    }
}
