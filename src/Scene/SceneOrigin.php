<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Scene;

/**
 * Where the active scene document came from, and therefore the only place it
 * may be saved to.
 *
 * Deriving the target from the scene's name wrote a second file next to the
 * loaded one: a second declaration of the same class for a PHP scene, a new
 * PHP scene nobody loads for a JSON one.
 *
 * Kept outside the document's data, which is what gets written to the file.
 */
final class SceneOrigin
{
    public const PHP = 'php';

    public const JSON = 'json';

    /** The document holds a prefab class's contents, not a scene. */
    public const PREFAB = 'prefab';

    /**
     * @param  string|null  $fileHash  md5 of the file as last read or written
     * @param  string|null  $contentHash  {@see contentHash()} of what the file holds
     * @param  string|null  $readOnly  why the file must not be rewritten
     * @param  list<array{entity: string, component: string, reason: string}>  $skipped  components the document could not take over from the scene
     */
    public function __construct(
        public readonly string $path,
        public readonly string $format,
        public readonly ?string $fileHash = null,
        public readonly ?string $contentHash = null,
        public readonly ?string $readOnly = null,
        public readonly array $skipped = [],
    ) {}

    public static function contentHash(mixed $data): string
    {
        return md5(serialize($data));
    }

    /** The same origin after its file was written with $data. */
    public function written(mixed $data): self
    {
        clearstatcache(true, $this->path);

        return new self($this->path, $this->format, md5_file($this->path) ?: null, self::contentHash($data), $this->readOnly, $this->skipped);
    }

    /** Why saving is refused, or null when the document can be saved. */
    public function saveRefusal(): ?string
    {
        $file = basename($this->path);
        if ($this->format === self::PREFAB) {
            return 'The open document is a prefab class; save it with create_prefab_class (the editor\'s Save button does).';
        }
        if ($this->skipped !== []) {
            return "{$file} cannot be saved: ".count($this->skipped).' component(s) of the scene could not be read into the editor ('
                .$this->skippedSummary().'), so saving would drop them.';
        }

        return $this->readOnly === null ? null : "{$file} is read-only in the editor: {$this->readOnly}.";
    }

    /**
     * The skipped components per class, with a few of the entities that have
     * one: a world can skip hundreds of the same.
     *
     * @return list<array{component: string, count: int, reason: string, entities: list<string>}>
     */
    public function skippedByClass(): array
    {
        $classes = [];
        foreach ($this->skipped as ['component' => $class, 'entity' => $entity, 'reason' => $reason]) {
            $classes[$class] ??= ['component' => $class, 'count' => 0, 'reason' => $reason, 'entities' => []];
            if ($classes[$class]['count']++ < 3) {
                $classes[$class]['entities'][] = $entity;
            }
        }

        return array_values($classes);
    }

    /** `Class1 (3x), Class2` for messages. */
    public function skippedSummary(): string
    {
        $counts = array_count_values(array_column($this->skipped, 'component'));
        $parts = [];
        foreach ($counts as $class => $count) {
            $short = str_contains($class, '\\') ? substr((string) strrchr($class, '\\'), 1) : $class;
            $parts[] = $short.($count > 1 ? " ({$count}x)" : '');
        }

        return implode(', ', $parts);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    public static function fromArray(mixed $data): ?self
    {
        if (! is_array($data) || ! is_string($data['path'] ?? null) || ! is_string($data['format'] ?? null)) {
            return null;
        }

        return new self(
            $data['path'],
            $data['format'],
            $data['fileHash'] ?? null,
            $data['contentHash'] ?? null,
            $data['readOnly'] ?? null,
            $data['skipped'] ?? [],
        );
    }
}
