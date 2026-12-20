<?php

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use PHPolygon\Editor\Command\EditorCommandBus;
use PHPolygon\Editor\Command\Meta\CommandDescriber;

#[Name('editor_list_commands')]
#[Description('List the editor commands runnable through editor_command, grouped, with each argument (name, type, required, default). Arguments sharing a oneOf label are alternatives. Filter with group, search or command. Works without an open project.')]
class ListCommandsTool extends Tool
{
    public function handle(Request $request, CommandDescriber $describer): Response
    {
        $bus = app(EditorCommandBus::class);
        $only = (string) $request->get('command', '');
        $group = strtolower((string) $request->get('group', ''));
        $search = strtolower((string) $request->get('search', ''));

        if ($only !== '' && $bus->getCommandClass($only) === null) {
            return Response::error($bus->unknownCommandMessage($only));
        }

        $grouped = [];
        $allGroups = [];
        $count = 0;
        foreach ($bus->getRegisteredCommands() as $name) {
            $class = $bus->getCommandClass($name);
            if ($class === null) {
                continue;
            }
            $entry = $describer->describe($name, $class);
            $key = $entry['group'];
            $allGroups[$key] = true;

            if (($only !== '' && $name !== $only)
                || ($group !== '' && $key !== $group)
                || ($search !== '' && ! str_contains(strtolower($name.' '.$entry['description']), $search))) {
                continue;
            }

            unset($entry['group']);
            $grouped[$key][] = $entry;
            $count++;
        }

        ksort($allGroups);
        ksort($grouped);
        if ($group !== '' && ! isset($allGroups[$group])) {
            return Response::error("Unknown group '{$group}'. Groups: ".implode(', ', array_keys($allGroups)));
        }

        return Response::text(json_encode([
            'count' => $count,
            'groups' => array_keys($allGroups),
            'commands' => (object) $grouped,
        ], JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'group' => $schema->string()
                ->description('Only this group, e.g. scene, entity, component, mesh, material, prefab, terrain, ui, panel, project.'),
            'search' => $schema->string()
                ->description('Only commands whose name or description contains this text.'),
            'command' => $schema->string()
                ->description('Describe exactly this command.'),
        ];
    }
}
