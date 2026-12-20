<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Command;

use PHPolygon\Editor\Command\Meta\Arg;
use PHPolygon\Editor\Command\Meta\CommandInfo;
use PHPolygon\Editor\EditorContext;
use RuntimeException;

/**
 * A tool workspace edits a copy of an entity's component values and writes all
 * of them back on "Apply to Entity". The revision of those values, taken when
 * the copy was made, tells whether somebody else has changed them since.
 */
#[CommandInfo('entity', 'Revision of component values of one entity; changes when any of them does.')]
#[Arg('entity', 'string', required: true)]
#[Arg('components', 'object', required: true, description: 'Component class => property names, or null for the whole component')]
class GetComponentRevisionCommand implements CommandInterface
{
    /** @param array<string, mixed> $args */
    public function __construct(private readonly array $args = []) {}

    /** @return array{revision: string} */
    public function execute(EditorContext $context): array
    {
        $doc = $context->getActiveDocument();
        if ($doc === null) {
            throw new RuntimeException('No active scene document');
        }
        $name = is_string($this->args['entity'] ?? null) ? $this->args['entity'] : '';
        $wanted = is_array($this->args['components'] ?? null) ? $this->args['components'] : [];
        $entity = $doc->getEntity($name) ?? throw new RuntimeException("Entity not found: {$name}");

        ksort($wanted);
        $state = [];
        foreach ($wanted as $class => $properties) {
            $state[$class] = null;
            foreach ($entity['components'] ?? [] as $component) {
                if (($component['_class'] ?? null) !== $class) {
                    continue;
                }
                if (is_array($properties)) {
                    $component = array_intersect_key($component, array_flip($properties));
                }
                ksort($component);
                $state[$class] = $component;
                break;
            }
        }

        return ['revision' => md5((string) json_encode($state))];
    }
}
