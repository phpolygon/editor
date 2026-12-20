<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Window;

use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Support\AssetRevision;

/**
 * Stops a command that arrives from outside the window from throwing away what
 * the user has not saved. `discardUnsaved` states that this is intended.
 */
final class UnsavedGuard
{
    /** Commands that replace an active document. */
    private const REPLACES = [
        'load_scene' => 'scene',
        'create_scene' => 'scene',
        'load_prefab_class' => 'scene',
        'import_gltf_scene' => 'scene',
        'load_ui_layout' => 'ui',
        'create_ui_layout' => 'ui',
        'load_panel_layout' => 'panel',
        'create_panel_layout' => 'panel',
    ];

    /** Commands that write a tool workspace's asset: kind and the arguments that name it. */
    private const WRITES_ASSET = [
        'save_mesh' => ['mesh', ['name']],
        'rename_mesh_asset' => ['mesh', ['name', 'newName']],
        'delete_mesh_asset' => ['mesh', ['name']],
        'save_material' => ['material', ['material.id']],
        'save_shader' => ['shader', ['name']],
        'save_terrain' => ['terrain', ['name']],
        'delete_terrain_asset' => ['terrain', ['name']],
    ];

    private const LABELS = ['scene' => 'scene', 'ui' => 'UI layout', 'panel' => 'panel layout'];

    public function __construct(private readonly PageState $page) {}

    /**
     * The reason to refuse an editor command, or null to run it.
     *
     * @param  array<string, mixed>  $arguments  of the command
     */
    public function refuseCommand(EditorContext $context, string $command, bool $discard, array $arguments = []): ?string
    {
        $asset = $discard ? null : $this->unsavedAsset($command, $arguments);
        if ($asset !== null) {
            return "The editor window has unsaved changes in the {$asset}, and {$command} would write over it. "
                .'Save it first, or ask the user and repeat with "discardUnsaved": true in the arguments.';
        }

        if ($command === 'save_scene' && $this->page->editingPrefab !== null) {
            return "The editor window has the prefab {$this->page->editingPrefab} open: saving it as a scene would write "
                .'a scene file nobody asked for. Use create_prefab_class to write the prefab, or load_scene first.';
        }

        $kind = self::REPLACES[$command] ?? null;
        if ($kind === null || $discard || ! $this->unsaved($context, $kind)) {
            return null;
        }

        return "The editor window has unsaved changes in the {$this->describe($context, $kind)}, and {$command} would "
            .'discard them. Save it first, or ask the user and repeat with "discardUnsaved": true in the arguments.';
    }

    /** @param  array<string, mixed>  $arguments */
    private function unsavedAsset(string $command, array $arguments): ?string
    {
        [$kind, $keys] = self::WRITES_ASSET[$command] ?? ['', []];
        foreach ($keys as $key) {
            $value = data_get($arguments, $key);
            if (is_string($value) && in_array($kind.':'.AssetRevision::fileName($value), $this->page->unsavedAssets, true)) {
                return $kind.' "'.AssetRevision::fileName($value).'"';
            }
        }

        return null;
    }

    /** The reason to refuse switching the window to another project, or null. */
    public function refuseProjectSwitch(EditorContext $context, string $dir, bool $discard): ?string
    {
        if ($discard || $context->projectDir === '' || realpath($dir) === realpath($context->projectDir)) {
            return null;
        }
        $lost = [];
        foreach (DocumentState::KINDS as $kind) {
            if ($this->unsaved($context, $kind)) {
                $lost[] = $this->describe($context, $kind);
            }
        }
        foreach ($this->page->unsavedAssets as $asset) {
            $lost[] = str_replace(':', ' ', $asset);
        }

        return $lost === [] ? null
            : 'The editor window has unsaved changes ('.implode(', ', $lost).') and opening another project would '
                .'discard them. Save first, or ask the user and repeat with discardUnsaved.';
    }

    public function unsaved(EditorContext $context, string $kind): bool
    {
        return $this->page->isUnsaved($kind) || DocumentState::isUnsaved($context, $kind);
    }

    private function describe(EditorContext $context, string $kind): string
    {
        $name = match ($kind) {
            'scene' => $context->getActiveDocument()?->getName(),
            'ui' => $context->getActiveWidgetDocument()?->getName(),
            default => $context->getActivePanelLayout()?->getName(),
        };

        return self::LABELS[$kind].($name === null ? '' : " \"{$name}\"");
    }
}
