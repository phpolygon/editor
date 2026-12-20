<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\EditorServer;
use App\Mcp\Tools\EditorCommandTool;
use App\Mcp\Tools\ListCommandsTool;
use App\Mcp\Tools\OpenProjectTool;
use App\Mcp\Tools\StatusTool;
use Illuminate\Support\Facades\File;
use PHPolygon\Editor\Command\EditorCommandBus;
use PHPolygon\Editor\EditorContext;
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

    /** @var list<string> */
    private array $scratch = [];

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

    public function test_reopening_the_same_project_keeps_the_unsaved_scene(): void
    {
        EditorServer::tool(OpenProjectTool::class, ['dir' => $this->fixture])->assertOk();
        $this->command('load_scene', ['sceneName' => 'MainScene']);
        $this->command('create_entity', ['name' => 'ReopenProbe']);

        EditorServer::tool(OpenProjectTool::class, ['dir' => $this->fixture])->assertOk();

        EditorServer::tool(StatusTool::class)->assertOk()->assertSee('"unsaved": true');
    }

    public function test_opening_another_project_drops_and_reports_the_unsaved_scene(): void
    {
        $other = $this->scratchProject();

        EditorServer::tool(OpenProjectTool::class, ['dir' => $this->fixture])->assertOk();
        $this->command('load_scene', ['sceneName' => 'MainScene']);
        $this->command('create_entity', ['name' => 'SwitchProbe']);

        EditorServer::tool(OpenProjectTool::class, ['dir' => $other])
            ->assertOk()
            ->assertSee('"discardedUnsavedScene": "MainScene"');

        EditorServer::tool(StatusTool::class)->assertOk()->assertSee('"activeScene": null');
    }

    public function test_status_compares_layouts_with_their_files(): void
    {
        EditorServer::tool(OpenProjectTool::class, ['dir' => $this->scratchProject()])->assertOk();

        $this->command('create_ui_layout', ['name' => 'hud']);
        $this->assertStatus('activeUiLayout', false);
        $context = app(EditorContext::class);
        $this->command('add_widget', ['parentId' => $context->getActiveWidgetDocument()?->getRootId(), 'type' => 'Label']);
        $this->assertStatus('activeUiLayout', true);
        $this->command('save_ui_layout');
        $this->assertStatus('activeUiLayout', false);
        $this->command('load_ui_layout', ['name' => 'hud']);
        $this->assertStatus('activeUiLayout', false);

        $this->command('create_panel_layout', ['name' => 'panel']);
        $this->assertStatus('activePanelLayout', false);
        $this->command('add_layout_element', ['id' => 'box']);
        $this->assertStatus('activePanelLayout', true);
        $this->command('save_panel_layout');
        $this->assertStatus('activePanelLayout', false);
    }

    public function test_a_loaded_terrain_can_be_saved_again_unchanged(): void
    {
        EditorServer::tool(OpenProjectTool::class, ['dir' => $this->scratchProject()])->assertOk();
        $this->command('save_terrain', ['name' => 'hill', 'gridWidth' => 9, 'gridDepth' => 9]);

        $loaded = app(EditorCommandBus::class)->dispatch('load_terrain', ['name' => 'hill']);

        $this->command('save_terrain', $loaded);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function command(string $command, array $arguments = []): void
    {
        EditorServer::tool(EditorCommandTool::class, [
            'command' => $command,
            'arguments' => json_encode((object) $arguments),
        ])->assertOk();
    }

    private function assertStatus(string $document, bool $unsaved): void
    {
        $context = app(EditorContext::class);
        $name = $document === 'activeUiLayout'
            ? $context->getActiveWidgetDocument()?->getName()
            : $context->getActivePanelLayout()?->getName();

        EditorServer::tool(StatusTool::class)->assertOk()->assertSee(
            "\"{$document}\": {\n        \"name\": \"{$name}\",\n        \"unsaved\": ".($unsaved ? 'true' : 'false'),
        );
    }

    /** A throwaway project, so that commands may write files. */
    private function scratchProject(): string
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mcp-test-'.bin2hex(random_bytes(6));
        mkdir($dir, 0o755, true);
        copy($this->fixture.'/phpolygon.project.json', $dir.'/phpolygon.project.json');
        $this->scratch[] = $dir;

        return $dir;
    }

    protected function tearDown(): void
    {
        foreach ($this->scratch as $dir) {
            File::deleteDirectory($dir);
        }
        parent::tearDown();
    }
}
