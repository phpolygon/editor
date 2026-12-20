<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Command;

use PHPolygon\Editor\Command\Meta\CommandInfo;
use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Project\ProjectAssetCache;
use PHPolygon\Rendering\MaterialRegistry;

#[CommandInfo('material', 'List material ids known to the project (registry and cache).')]
class ListMaterialsCommand implements CommandInterface
{
    /** @param array<string, mixed> $args */
    public function __construct(private readonly array $args = []) {}

    public function execute(EditorContext $context): array
    {
        $ids = array_values(array_unique(array_merge(
            MaterialRegistry::ids(),
            ProjectAssetCache::materialIds($context->projectDir),
        )));
        sort($ids);

        return ['materials' => $ids];
    }
}
