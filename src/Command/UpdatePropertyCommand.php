<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Command;

use PHPolygon\Editor\Command\Meta\Arg;
use PHPolygon\Editor\Command\Meta\CommandInfo;
use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Scene\PrefabOverrides;
use RuntimeException;

#[CommandInfo('component', 'Set one component property.')]
#[Arg('entity', 'string', required: true, description: 'Entity name')]
#[Arg('component', 'string', required: true, description: 'Fully qualified component class (see list_components)')]
#[Arg('property', 'string', required: true)]
#[Arg('value', 'mixed', required: true, description: 'For an entity reference: the target entity name or id (a list or map of them for arrays)')]
class UpdatePropertyCommand implements CommandInterface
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
        $property = is_string($this->args['property'] ?? null) ? $this->args['property'] : null;
        $value = $this->args['value'] ?? null;

        if ($entityName === null || $componentClass === null || $property === null) {
            throw new RuntimeException("Missing 'entity', 'component', or 'property' argument");
        }

        $doc->applyPropertyEdits(PrefabOverrides::markCreatable($doc, [[
            'entity' => $entityName,
            'component' => $componentClass,
            'properties' => [$property => $value],
        ]]));

        // On a prefab instance, a value equal to the prefab's own is not an
        // override — see {@see PrefabOverrides}.
        PrefabOverrides::prune($doc, [$entityName]);

        return ['entity' => $entityName, 'component' => $componentClass, 'property' => $property];
    }
}
