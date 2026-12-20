<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Command;

use PHPolygon\Editor\Command\Meta\Arg;
use PHPolygon\Editor\Command\Meta\CommandInfo;
use PHPolygon\Editor\EditorContext;
use RuntimeException;

#[CommandInfo('component', 'Remove a component from an entity.')]
#[Arg('entity', 'string', required: true, description: 'Entity name')]
#[Arg('component', 'string', required: true, description: 'Fully qualified component class (see list_components)')]
class RemoveComponentCommand implements CommandInterface
{
    /** @param array<string, mixed> $args */
    public function __construct(private readonly array $args = []) {}

    public function execute(EditorContext $context): array
    {
        $doc = $context->getActiveDocument();
        if ($doc === null) {
            throw new RuntimeException('No active scene document');
        }

        $entityName = is_string($this->args['entity'] ?? null) ? $this->args['entity'] : null;
        $componentClass = is_string($this->args['component'] ?? null) ? $this->args['component'] : null;

        if ($entityName === null || $componentClass === null) {
            throw new RuntimeException("Missing 'entity' or 'component' argument");
        }

        $doc->removeComponent($entityName, $componentClass);

        return ['entity' => $entityName, 'removed' => $componentClass];
    }
}
