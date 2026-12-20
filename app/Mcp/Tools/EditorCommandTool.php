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

#[Name('editor_command')]
#[Description(<<<'TXT'
Execute any PHPolygon editor command through the command bus. Open a project first with editor_open_project.

Do not guess command or argument names: call editor_list_commands (filter by group, search or command)
to get every command with its arguments, types and defaults. editor_status shows the open project and
the active documents. Returns the command result as JSON, or an error that names the expected arguments.
TXT)]
class EditorCommandTool extends Tool
{
    public function handle(Request $request): Response
    {
        $command = (string) $request->get('command', '');
        if ($command === '') {
            return Response::error('Missing "command".');
        }

        $rawArgs = $request->get('arguments', '{}');
        if (is_array($rawArgs)) {
            $args = $rawArgs;
        } else {
            $args = json_decode((string) $rawArgs, true);
            if (! is_array($args)) {
                return Response::error('"arguments" must be a JSON object, e.g. {"name":"Player"}.');
            }
        }

        $bus = app(EditorCommandBus::class);
        $class = $bus->getCommandClass($command);
        if ($class === null) {
            return Response::error($bus->unknownCommandMessage($command).' See editor_list_commands.');
        }

        $describer = app(CommandDescriber::class);
        $expected = 'Expected: '.$describer->signature($command, $class);

        $errors = $describer->validate($class, $args);
        if ($errors !== []) {
            return Response::error("Invalid arguments for {$command}: ".implode('; ', $errors).". {$expected}");
        }

        try {
            $result = $bus->dispatch($command, $args);
        } catch (\Throwable $e) {
            return Response::error($e->getMessage()." ({$expected})");
        }

        return Response::text(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'command' => $schema->string()
                ->description('The snake_case command name, e.g. list_scenes, create_entity, save_mesh.')
                ->required(),
            'arguments' => $schema->string()
                ->description('JSON object with the command arguments, e.g. {"name":"Player"}. Defaults to {}.'),
        ];
    }
}
