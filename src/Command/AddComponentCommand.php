<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Command;

use PHPolygon\Editor\Command\Meta\Arg;
use PHPolygon\Editor\Command\Meta\CommandInfo;
use PHPolygon\Editor\EditorContext;
use RuntimeException;

#[CommandInfo('component', 'Add a component to an entity.')]
#[Arg('entity', 'string', required: true, description: 'Entity name')]
#[Arg('component', 'string', required: true, description: 'Fully qualified component class (see list_components)')]
class AddComponentCommand implements CommandInterface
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

        // Get defaults from schema
        $defaults = [];
        if ($context->components->has($componentClass)) {
            $schema = $context->components->get($componentClass);
            foreach ($schema->properties as $prop) {
                if ($prop->default !== null) {
                    $defaults[$prop->name] = $prop->default;
                }
            }
        }

        $doc->addComponent($entityName, $componentClass, $defaults);

        return ['entity' => $entityName, 'component' => $componentClass];
    }
}
