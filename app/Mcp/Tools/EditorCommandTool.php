<?php

namespace App\Mcp\Tools;

use App\Mcp\Window\WindowRouter;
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

While an editor window is running, commands act on its open project and documents and the user sees the
result. A command that would discard the user's unsaved changes is refused; add "discardUnsaved": true to
the arguments only after the user has agreed.
TXT)]
class EditorCommandTool extends Tool
{
    /** Runs in the editor window when one is running, else here. */
    public function handle(Request $request): Response
    {
        $mutates = preg_match('/^(list|get)_/', (string) $request->get('command', '')) !== 1;

        return app(WindowRouter::class)->run('editor_command', $request->all(), $mutates, fn () => $this->local($request));
    }

    public function local(Request $request): Response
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

        // Only the window needs it (see UnsavedGuard); the commands do not know it.
        unset($args['discardUnsaved']);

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
