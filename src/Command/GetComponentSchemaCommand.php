<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Command;

use PHPolygon\Editor\Command\Meta\Arg;
use PHPolygon\Editor\Command\Meta\CommandInfo;
use PHPolygon\Editor\EditorContext;
use RuntimeException;

#[CommandInfo('component', 'Property names, types and editor hints of a component.')]
#[Arg('className', 'string', description: 'Component class', oneOf: 'class')]
#[Arg('class', 'string', description: 'Alias of className', oneOf: 'class')]
class GetComponentSchemaCommand implements CommandInterface
{
    /** @param array<string, mixed> $args */
    public function __construct(private readonly array $args = []) {}

    public function execute(EditorContext $context): array
    {
        // The frontend bridge sends `className`; accept `class` too for callers
        // using the shorter key.
        $class = $this->args['className'] ?? $this->args['class'] ?? null;
        if (! is_string($class) || $class === '') {
            throw new RuntimeException("Missing 'className' argument");
        }

        // resolve() (not get()) so nested #[Serializable] value objects such as
        // Feature/Bug — which live inside a component's array but aren't entity
        // components — are extracted on demand for the inspector.
        return $context->components->resolve($class)->toArray();
    }
}
