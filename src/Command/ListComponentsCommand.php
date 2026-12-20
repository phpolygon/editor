<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Command;

use PHPolygon\Editor\Command\Meta\Arg;
use PHPolygon\Editor\Command\Meta\CommandInfo;
use PHPolygon\Editor\EditorContext;

#[CommandInfo('component', 'List the component classes of the engine and the project.')]
#[Arg('grouped', 'bool', default: false, description: 'Group by category')]
class ListComponentsCommand implements CommandInterface
{
    /** @param array<string, mixed> $args */
    public function __construct(private readonly array $args = []) {}

    public function execute(EditorContext $context): array
    {
        $grouped = $this->args['grouped'] ?? false;

        if ($grouped) {
            $result = [];
            foreach ($context->components->getByCategory() as $cat => $schemas) {
                $result[$cat] = array_map(fn ($s) => $s->toArray(), $schemas);
            }

            return ['categories' => $result];
        }

        return ['components' => $context->components->toArray()];
    }
}
