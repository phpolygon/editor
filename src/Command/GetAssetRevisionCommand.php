<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Command;

use PHPolygon\Editor\Command\Meta\Arg;
use PHPolygon\Editor\Command\Meta\CommandInfo;
use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Support\AssetRevision;
use RuntimeException;

#[CommandInfo('asset', 'Revision of an asset file; pass it as expectedRevision to a save command to refuse overwriting later changes.')]
#[Arg('kind', 'string', required: true, description: 'mesh, material, shader, terrain, audio or texture')]
#[Arg('name', 'string', required: true, description: 'Asset name')]
class GetAssetRevisionCommand implements CommandInterface
{
    /** @param array<string, mixed> $args */
    public function __construct(private readonly array $args = []) {}

    public function execute(EditorContext $context): array
    {
        $kind = is_string($this->args['kind'] ?? null) ? $this->args['kind'] : '';
        $name = is_string($this->args['name'] ?? null) ? $this->args['name'] : '';
        if ($kind === '' || $name === '') {
            throw new RuntimeException("Missing 'kind' or 'name' argument");
        }

        return ['revision' => AssetRevision::of($context, $kind, $name)];
    }
}
