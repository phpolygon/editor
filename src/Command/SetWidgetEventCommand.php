<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Command;

use PHPolygon\Editor\Command\Meta\Arg;
use PHPolygon\Editor\Command\Meta\CommandInfo;
use PHPolygon\Editor\EditorContext;
use RuntimeException;

/**
 * Map a widget event (e.g. 'click', 'change') to a context action, or remove it.
 *
 * args: { id, event, action }. A null/empty `action` removes the mapping.
 */
#[CommandInfo('ui', 'Map a widget event to an action, or remove it.')]
#[Arg('id', 'string', required: true)]
#[Arg('event', 'string', required: true, description: 'e.g. click, change')]
#[Arg('action', 'string', description: 'Omit to remove the mapping')]
class SetWidgetEventCommand implements CommandInterface
{
    /** @param  array<string, mixed>  $args */
    public function __construct(private readonly array $args = []) {}

    /** @return array<string, mixed> */
    public function execute(EditorContext $context): array
    {
        $doc = $context->getActiveWidgetDocument();
        if ($doc === null) {
            throw new RuntimeException('No active UI layout');
        }

        $id = is_string($this->args['id'] ?? null) ? $this->args['id'] : '';
        $event = is_string($this->args['event'] ?? null) ? $this->args['event'] : '';
        if ($event === '') {
            throw new RuntimeException("Missing 'event' argument");
        }
        $action = is_string($this->args['action'] ?? null) ? $this->args['action'] : null;

        $doc->setEvent($id, $event, $action);
        $context->persistActiveWidgetDocument();

        return $doc->toArray();
    }
}
