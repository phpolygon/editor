<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Support;

use RuntimeException;
use stdClass;

/**
 * Rewrites a JSON file in the style it already has, so that a save changes
 * only the values that changed: line breaks, indentation, final newline, `1.0` and `{}`.
 */
final class JsonFile
{
    public static function write(string $path, mixed $data): void
    {
        $original = is_file($path) ? (string) file_get_contents($path) : null;
        if (file_put_contents($path, self::encode($data, $original)) === false) {
            throw new RuntimeException("Failed to write {$path}");
        }
    }

    public static function encode(mixed $data, ?string $original): string
    {
        $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
        if ($original === null) {
            return json_encode($data, $flags);
        }

        // Non-ASCII written as it is stays so; `\uXXXX` escapes stay escapes.
        if (preg_match('/[\x80-\xff]/', $original) === 1) {
            $flags |= JSON_UNESCAPED_UNICODE;
        }
        // A file on one line stays on one line.
        if (! str_contains(rtrim($original), "\n")) {
            $flags &= ~JSON_PRETTY_PRINT;
        }
        $json = json_encode(
            self::keepEmptyObjects($data, json_decode($original)),
            $flags | JSON_PRESERVE_ZERO_FRACTION,
        );

        if (preg_match('/^[\[{]\r?\n( +|\t)/', $original, $indent) === 1 && $indent[1] !== '    ') {
            $json = (string) preg_replace_callback(
                '/^(?: {4})+/m',
                static fn (array $match): string => str_repeat($indent[1], intdiv(strlen($match[0]), 4)),
                $json,
            );
        }
        $newline = str_contains($original, "\r\n") ? "\r\n" : "\n";
        $json = str_replace(["\r\n", "\n"], ["\n", $newline], $json);

        return str_ends_with($original, "\n") ? $json.$newline : $json;
    }

    /** PHP's arrays cannot tell `{}` from `[]`; the file being replaced can. */
    private static function keepEmptyObjects(mixed $data, mixed $original): mixed
    {
        if (! is_array($data)) {
            return $data;
        }
        if ($data === []) {
            return $original instanceof stdClass ? new stdClass : [];
        }
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::keepEmptyObjects($value, match (true) {
                    $original instanceof stdClass => $original->{$key} ?? null,
                    is_array($original) => $original[$key] ?? null,
                    default => null,
                });
            }
        }

        return $data;
    }
}
