<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\EditorServer;
use App\Mcp\Tools\EditorCommandTool;
use App\Mcp\Tools\OpenProjectTool;
use App\Mcp\Tools\StatusTool;
use App\Mcp\Window\WindowConnection;
use App\Mcp\Window\WindowGateway;
use App\Mcp\Window\WindowUnreachable;
use PHPolygon\Editor\EditorContext;
use Tests\TestCase;

/** Where an MCP call runs: in a running window or in the server's own process. */
class WindowRouterTest extends TestCase
{
    private FakeGateway $gateway;

    private string $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = base_path('tests/e2e/fixtures/sample-project');
        $this->gateway = new FakeGateway;
        $this->app->instance(WindowGateway::class, $this->gateway);
    }

    public function test_without_a_window_tools_run_here(): void
    {
        EditorServer::tool(StatusTool::class)->assertOk()->assertSee('"mode": "standalone"');
        EditorServer::tool(OpenProjectTool::class, ['dir' => $this->fixture])->assertOk()->assertSee('"opened": true');
        $this->assertSame([], $this->gateway->calls);
    }

    public function test_with_a_window_tools_run_there(): void
    {
        $this->gateway->window = 100;

        EditorServer::tool(EditorCommandTool::class, ['command' => 'list_scenes', 'arguments' => '{}'])
            ->assertOk()->assertSee('from window 100');
        $this->assertSame([['editor_command', ['command' => 'list_scenes', 'arguments' => '{}']]], $this->gateway->calls);
    }

    public function test_an_error_from_the_window_stays_an_error(): void
    {
        $this->gateway->window = 100;
        $this->gateway->reply = ['text' => 'refused: unsaved changes', 'isError' => true];

        EditorServer::tool(EditorCommandTool::class, ['command' => 'load_scene'])
            ->assertHasErrors(['refused: unsaved changes']);
    }

    public function test_a_closed_window_stops_the_next_command_and_drops_local_state(): void
    {
        EditorServer::tool(OpenProjectTool::class, ['dir' => $this->fixture])->assertOk();
        $this->gateway->window = 100;
        EditorServer::tool(StatusTool::class)->assertOk();
        $this->gateway->window = null;

        EditorServer::tool(EditorCommandTool::class, ['command' => 'create_scene', 'arguments' => '{"name":"Lost"}'])
            ->assertHasErrors(['no longer running', 'NOT executed']);

        $this->assertNull(session('editor_project_dir'));
        $this->assertSame('', app(EditorContext::class)->projectDir);
        $this->assertFileDoesNotExist($this->fixture.'/src/Scene/Lost.php');
        EditorServer::tool(StatusTool::class)->assertOk()->assertSee('"projectOpen": false');
    }

    public function test_a_window_that_appears_is_announced_before_anything_runs_in_it(): void
    {
        EditorServer::tool(OpenProjectTool::class, ['dir' => $this->fixture])->assertOk();
        EditorServer::tool(EditorCommandTool::class, ['command' => 'load_scene', 'arguments' => '{"sceneName":"MainScene"}'])->assertOk();
        EditorServer::tool(EditorCommandTool::class, ['command' => 'create_entity', 'arguments' => '{"name":"Draft"}'])->assertOk();
        $this->gateway->window = 100;

        EditorServer::tool(EditorCommandTool::class, ['command' => 'save_scene'])
            ->assertHasErrors(['window is running now', 'MainScene']);
        $this->assertSame([], $this->gateway->calls);

        EditorServer::tool(EditorCommandTool::class, ['command' => 'save_scene'])->assertOk();
        $this->assertCount(1, $this->gateway->calls);
    }

    public function test_a_restarted_window_is_announced(): void
    {
        $this->gateway->window = 100;
        EditorServer::tool(StatusTool::class)->assertOk();
        $this->gateway->window = 200;

        EditorServer::tool(EditorCommandTool::class, ['command' => 'save_scene'])->assertHasErrors(['restarted']);
    }

    public function test_reading_neither_stops_at_nor_uses_up_a_closed_window(): void
    {
        $this->gateway->window = 100;
        EditorServer::tool(StatusTool::class)->assertOk();
        $this->gateway->window = null;

        EditorServer::tool(StatusTool::class)->assertOk()->assertSee('"mode": "standalone"');
        EditorServer::tool(EditorCommandTool::class, ['command' => 'save_scene'])
            ->assertHasErrors(['no longer running']);
    }

    public function test_reading_does_not_use_up_the_notice_of_a_new_window(): void
    {
        EditorServer::tool(OpenProjectTool::class, ['dir' => $this->fixture])->assertOk();
        $this->gateway->window = 100;
        EditorServer::tool(StatusTool::class)->assertOk();
        EditorServer::tool(EditorCommandTool::class, ['command' => 'list_scenes'])->assertOk();

        EditorServer::tool(EditorCommandTool::class, ['command' => 'save_scene'])
            ->assertHasErrors(['window is running now']);
    }

    public function test_opening_a_project_runs_and_reports_the_change(): void
    {
        $this->gateway->window = 100;
        EditorServer::tool(StatusTool::class)->assertOk();
        $this->gateway->window = null;

        EditorServer::tool(OpenProjectTool::class, ['dir' => $this->fixture])
            ->assertOk()->assertSee(['"opened": true', 'no longer running']);
        EditorServer::tool(EditorCommandTool::class, ['command' => 'list_scenes'])->assertOk();
        EditorServer::tool(EditorCommandTool::class, ['command' => 'load_scene', 'arguments' => '{"sceneName":"MainScene"}'])->assertOk();
    }

    public function test_a_lost_answer_is_reported_as_unknown_and_not_replayed_here(): void
    {
        $this->gateway->window = 100;
        $this->gateway->failure = new WindowUnreachable('The window closed while handling the request.', true);

        EditorServer::tool(EditorCommandTool::class, ['command' => 'create_scene', 'arguments' => '{"name":"Twice"}'])
            ->assertHasErrors(['unknown']);
        $this->assertFileDoesNotExist($this->fixture.'/src/Scene/Twice.php');
    }

    public function test_a_busy_window_executes_nothing(): void
    {
        $this->gateway->connectFailure = new WindowUnreachable('The window does not answer.', false);

        EditorServer::tool(OpenProjectTool::class, ['dir' => $this->fixture])->assertHasErrors(['Nothing was executed']);
    }
}

class FakeGateway implements WindowGateway
{
    public ?int $window = null;

    /** @var array{text: string, isError: bool}|null */
    public ?array $reply = null;

    public ?WindowUnreachable $failure = null;

    public ?WindowUnreachable $connectFailure = null;

    /** @var list<array{0: string, 1: array<string, mixed>}> */
    public array $calls = [];

    public function connect(): ?WindowConnection
    {
        if ($this->connectFailure !== null) {
            throw $this->connectFailure;
        }
        if ($this->window === null) {
            return null;
        }

        return new class($this, $this->window) implements WindowConnection
        {
            public function __construct(private readonly FakeGateway $gateway, private readonly int $window) {}

            public function id(): int
            {
                return $this->window;
            }

            public function call(string $tool, array $arguments): array
            {
                $this->gateway->calls[] = [$tool, $arguments];
                if ($this->gateway->failure !== null) {
                    throw $this->gateway->failure;
                }

                return $this->gateway->reply ?? ['text' => "from window {$this->window}", 'isError' => false];
            }

            public function close(): void {}
        };
    }
}
