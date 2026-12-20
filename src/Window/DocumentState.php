<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Window;

use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Support\Path;
use PHPolygon\Editor\UI\WidgetDocument;
use PHPolygon\UI\PanelLayout;

/**
 * What the active documents look like right now: which there are and whether
 * they hold changes that are not on disk.
 */
final class DocumentState
{
    public const KINDS = ['scene', 'ui', 'panel'];

    public static function isUnsaved(EditorContext $context, string $kind): bool
    {
        if ($kind === 'scene') {
            return $context->getActiveDocument()?->isDirty() ?? false;
        }

        // Layout documents carry no dirty flag, so they are compared with what
        // loading their file would produce.
        if ($kind === 'ui') {
            $document = $context->getActiveWidgetDocument();
            if ($document === null) {
                return false;
            }
            $data = self::readJson(Path::join($context->getUiDir(), $document->getName().'.ui.json'));

            return $data === null
                || self::normalise(WidgetDocument::fromFileArray($data)->toFileArray()) != self::normalise($document->toFileArray());
        }

        $layout = $context->getActivePanelLayout();
        if ($layout === null) {
            return false;
        }
        $path = Path::join($context->getPanelLayoutsDir(), $layout->getName().'.layout.json');

        return ! is_file($path)
            || self::normalise(PanelLayout::loadFile($path)->toArray()) != self::normalise($layout->toArray());
    }

    /**
     * A comparable picture of every active document. Two snapshots tell which
     * documents a command replaced or changed.
     *
     * @return array<string, array{document: object, content: string, unsaved: bool}|null>
     */
    public static function snapshot(EditorContext $context): array
    {
        $documents = [
            'scene' => $context->getActiveDocument(),
            'ui' => $context->getActiveWidgetDocument(),
            'panel' => $context->getActivePanelLayout(),
        ];

        $snapshot = [];
        foreach ($documents as $kind => $document) {
            $snapshot[$kind] = $document === null ? null : [
                'document' => $document,
                'content' => md5(serialize([$document->getName(), $kind === 'scene'
                    ? $document->getEntities()
                    : $document->toArray()])),
                'unsaved' => self::isUnsaved($context, $kind),
            ];
        }

        return $snapshot;
    }

    /** @return array<string, mixed>|null */
    private static function readJson(string $path): ?array
    {
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($data) ? $data : null;
    }

    private static function normalise(mixed $value): mixed
    {
        return json_decode((string) json_encode($value), true);
    }
}
