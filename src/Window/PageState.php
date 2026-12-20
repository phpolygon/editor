<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Window;

/**
 * What only the page knows about the user's work, as last reported by it. Lives
 * as a singleton in the window's long-running application.
 */
final class PageState
{
    /** @var array<string, bool> document kinds with unsaved changes on screen */
    private array $unsaved = [];

    public ?string $editingPrefab = null;

    /** @var list<string> tool workspace documents with unsaved changes, as "kind:name" */
    public array $unsavedAssets = [];

    /**
     * Counts outside commands that changed a document. A report from a page
     * that has not caught up with the latest one is outdated.
     */
    public int $revision = 0;

    public function markUnsaved(string $kind, bool $unsaved): void
    {
        $this->unsaved[$kind] = $unsaved;
    }

    public function isUnsaved(string $kind): bool
    {
        return $this->unsaved[$kind] ?? false;
    }
}
