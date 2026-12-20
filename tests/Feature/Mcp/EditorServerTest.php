<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\EditorServer;
use App\Mcp\Tools\EditorCommandTool;
use App\Mcp\Tools\ListCommandsTool;
use App\Mcp\Tools\OpenProjectTool;
use App\Mcp\Tools\StatusTool;
use Tests\TestCase;

/**
 * Exercises the MCP tools the same way a stdio client would: through the
 * server's tool() test helper. The fixture project is opened, then editor
 * commands run against it — proving the tools drive the command bus and that
 * project state survives between tool calls within a process.
 */
class EditorServerTest extends TestCase
{
    private string $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = base_path('tests/e2e/fixtures/sample-project');
    }

    public function test_open_project_opens_the_fixture(): void
    {
        EditorServer::tool(OpenProjectTool::class, ['dir' => $this->fixture])
            ->assertOk()
            ->assertSee('"opened": true')
            ->assertSee('E2E Sample Project');
    }

    public function test_open_project_errors_for_missing_directory(): void
    {
        EditorServer::tool(OpenProjectTool::class, ['dir' => $this->fixture.'/does-not-exist'])
            ->assertHasErrors();
    }

    public function test_editor_command_lists_scenes_after_opening(): void
    {
        EditorServer::tool(OpenProjectTool::class, ['dir' => $this->fixture])->assertOk();

        EditorServer::tool(EditorCommandTool::class, [
            'command' => 'list_scenes',
            'arguments' => '{}',
        ])
            ->assertOk()
            ->assertSee('MainScene');
    }

    public function test_editor_command_reports_component_registry(): void
    {
        EditorServer::tool(OpenProjectTool::class, ['dir' => $this->fixture])->assertOk();

        EditorServer::tool(EditorCommandTool::class, [
            'command' => 'list_components',
            'arguments' => '{"grouped":false}',
        ])
            ->assertOk()
            ->assertSee('Transform');
    }

    public function test_editor_command_errors_for_unknown_command(): void
    {
        EditorServer::tool(OpenProjectTool::class, ['dir' => $this->fixture])->assertOk();

        EditorServer::tool(EditorCommandTool::class, [
            'command' => 'nope_not_a_real_command',
            'arguments' => '{}',
        ])
            ->assertHasErrors();
    }

    public function test_editor_command_rejects_invalid_json_arguments(): void
    {
        EditorServer::tool(EditorCommandTool::class, [
            'command' => 'list_scenes',
            'arguments' => 'this is not json',
        ])
            ->assertHasErrors();
    }

    public function test_editor_command_requires_a_command_name(): void
    {
        EditorServer::tool(EditorCommandTool::class, [
            'command' => '',
            'arguments' => '{}',
        ])
            ->assertHasErrors();
    }

    public function test_list_commands_describes_arguments_and_filters(): void
    {
        EditorServer::tool(ListCommandsTool::class, ['command' => 'create_primitive'])
            ->assertOk()
            ->assertSee('"count":1')
            ->assertSee('{"name":"type","type":"string","required":true');

        EditorServer::tool(ListCommandsTool::class, ['group' => 'ui', 'search' => 'binding'])
            ->assertOk()
            ->assertSee('set_widget_binding')
            ->assertDontSee('create_entity');

        EditorServer::tool(ListCommandsTool::class, ['group' => 'nope'])->assertHasErrors();
    }

    public function test_invalid_arguments_name_the_expected_ones(): void
    {
        EditorServer::tool(EditorCommandTool::class, [
            'command' => 'rename_entity',
            'arguments' => '{"oldNme":"A"}',
        ])->assertHasErrors([
            "missing required argument 'oldName'",
            "unknown argument 'oldNme'",
            'Expected: rename_entity {oldName: string, newName: string}',
        ]);

        EditorServer::tool(EditorCommandTool::class, [
            'command' => 'load_scene',
            'arguments' => '{}',
        ])->assertHasErrors(["one of 'sceneName', 'scene' is required"]);
    }

    public function test_unknown_command_suggests_close_names(): void
    {
        EditorServer::tool(EditorCommandTool::class, ['command' => 'scene_list'])
            ->assertHasErrors(['Did you mean: list_scenes']);
    }

    public function test_status_reports_project_and_unsaved_scene(): void
    {
        EditorServer::tool(StatusTool::class)->assertOk()->assertSee('"projectOpen": false');

        EditorServer::tool(OpenProjectTool::class, ['dir' => $this->fixture])->assertOk();
        EditorServer::tool(EditorCommandTool::class, [
            'command' => 'load_scene',
            'arguments' => '{"sceneName":"MainScene"}',
        ])->assertOk();

        EditorServer::tool(StatusTool::class)
            ->assertOk()
            ->assertSee('E2E Sample Project')
            ->assertSee('"editorEngineVersion": "')
            ->assertSee('"name": "MainScene"')
            ->assertSee('"unsaved": false');

        // In memory only: create_entity does not write to disk.
        EditorServer::tool(EditorCommandTool::class, [
            'command' => 'create_entity',
            'arguments' => '{"name":"StatusProbe"}',
        ])->assertOk();

        EditorServer::tool(StatusTool::class)->assertOk()->assertSee('"unsaved": true');
    }
}
