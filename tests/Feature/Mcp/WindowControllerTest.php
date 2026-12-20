<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * The window's side of the bridge, driven as the desktop driver does it: a JSON
 * request through the HTTP kernel that carries the bridge attribute and the
 * page's session cookie.
 */
class WindowControllerTest extends TestCase
{
    private string $project;

    /** @var array<string, string> */
    private array $cookies = [];

    protected function setUp(): void
    {
        parent::setUp();
        // One folder and a namespace of its own: a scene class can be declared
        // only once per process, and other tests load the fixture itself.
        $this->project = sys_get_temp_dir().DIRECTORY_SEPARATOR.'editor-window-test-'.getmypid();
        File::deleteDirectory($this->project);
        File::copyDirectory(base_path('tests/e2e/fixtures/sample-project'), $this->project);
        foreach (['phpolygon.project.json', 'src/Scene/MainScene.php'] as $file) {
            File::replaceInFile('SampleProject', 'WindowProject', $this->project.'/'.$file);
        }
        $this->tool('editor_open_project', ['dir' => $this->project]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->project);
        parent::tearDown();
    }

    public function test_the_route_does_not_exist_for_the_page_or_the_network(): void
    {
        $this->postJson('/api/editor/external', ['tool' => 'editor_status'])->assertNotFound();
        $this->postJson('/api/editor/external', ['tool' => 'editor_status'], ['Nativephp-Vio.bridge' => '1'])->assertNotFound();
    }

    public function test_status_reports_window_mode(): void
    {
        [$body, $event] = $this->tool('editor_status');

        $this->assertStringContainsString('"mode": "window"', $body['text']);
        $this->assertNull($event);
    }

    public function test_reading_commands_raise_no_event(): void
    {
        [, $event] = $this->command('list_scenes');

        $this->assertNull($event);
    }

    public function test_an_edit_tells_the_page_what_changed(): void
    {
        [, $loaded] = $this->command('load_scene', ['sceneName' => 'MainScene']);
        $this->assertSame(['scene'], $loaded['replaced']);
        $this->assertSame('MainScene', $loaded['sceneName']);

        [, $created] = $this->command('create_entity', ['name' => 'FromOutside']);

        $this->assertSame(['scene'], $created['changed']);
        $this->assertSame([], $created['replaced']);
        $this->assertFalse($created['assets']);
        $state = $this->page('GET', '/api/editor/state');
        $this->assertTrue($state['scene']['unsaved']);
        $this->assertContains('FromOutside', array_column($state['scene']['entities'], 'name'));
    }

    public function test_writing_files_is_announced_and_saving_cleans_the_scene(): void
    {
        $this->command('load_scene', ['sceneName' => 'MainScene']);
        $this->command('create_entity', ['name' => 'Kept']);

        [, $saved] = $this->command('save_scene');

        $this->assertTrue($saved['files']);
        $this->assertFalse($saved['assets']);
        $this->assertSame(['scene'], $saved['changed']);
        $this->assertFalse($this->page('GET', '/api/editor/state')['scene']['unsaved']);
    }

    public function test_unsaved_scene_changes_are_not_discarded_unless_asked_to(): void
    {
        $this->command('load_scene', ['sceneName' => 'MainScene']);
        $this->command('create_entity', ['name' => 'Precious']);

        foreach (['load_scene' => ['sceneName' => 'MainScene'], 'create_scene' => ['name' => 'Other']] as $command => $args) {
            [$body] = $this->command($command, $args);
            $this->assertTrue($body['isError'], $command);
            $this->assertStringContainsString('unsaved changes in the scene', $body['text']);
        }
        $this->assertFileDoesNotExist($this->project.'/src/Scene/Other.php');

        [$body] = $this->command('load_scene', ['sceneName' => 'MainScene', 'discardUnsaved' => true]);
        $this->assertFalse($body['isError'], $body['text']);
    }

    public function test_work_only_the_page_knows_of_is_protected_too(): void
    {
        $this->command('load_scene', ['sceneName' => 'MainScene']);
        $this->report(['scene' => true]);

        [$body] = $this->command('load_scene', ['sceneName' => 'MainScene']);

        $this->assertTrue($body['isError']);
    }

    public function test_unsaved_workspace_documents_are_not_written_over(): void
    {
        $this->report(['assets' => ['material:gold', 'mesh:my_crate']]);

        foreach ([
            'save_material' => ['material' => ['id' => 'gold']],
            'save_mesh' => ['name' => 'my crate', 'nodes' => [['id' => 'box', 'type' => 'box']], 'output' => 'box'],
            'delete_mesh_asset' => ['name' => 'my_crate'],
        ] as $command => $args) {
            [$body] = $this->command($command, $args);
            $this->assertTrue($body['isError'], $command);
            $this->assertStringContainsString('unsaved changes', $body['text']);
        }
        $this->assertFileDoesNotExist($this->project.'/assets/materials/gold.material.json');

        [$other] = $this->command('save_material', ['material' => ['id' => 'silver']]);
        $this->assertFalse($other['isError'], $other['text']);

        [$forced, $event] = $this->command('save_material', ['material' => ['id' => 'gold'], 'discardUnsaved' => true]);
        $this->assertFalse($forced['isError'], $forced['text']);
        $this->assertTrue($event['files']);
    }

    public function test_an_outdated_page_report_is_ignored(): void
    {
        $this->command('load_scene', ['sceneName' => 'MainScene']);
        $this->command('create_entity', ['name' => 'A']);
        $this->command('save_scene');

        $this->report(['scene' => true, 'revision' => 1]);   // sent before the save

        [$body] = $this->command('load_scene', ['sceneName' => 'MainScene']);
        $this->assertFalse($body['isError'], $body['text']);
    }

    public function test_a_prefab_session_is_not_saved_as_a_scene(): void
    {
        $this->command('load_scene', ['sceneName' => 'MainScene']);
        $this->report(['editingPrefab' => 'SampleProject\\Prefab\\Crate']);

        [$body] = $this->command('save_scene');

        $this->assertTrue($body['isError']);
        $this->assertStringContainsString('create_prefab_class', $body['text']);
    }

    public function test_unsaved_ui_layouts_are_protected(): void
    {
        [$created] = $this->command('create_ui_layout', ['name' => 'Hud']);
        $root = json_decode($created['text'], true)['root']['_id'];
        $this->command('add_widget', ['parentId' => $root, 'type' => 'Label']);

        [$body] = $this->command('create_ui_layout', ['name' => 'Menu']);
        $this->assertTrue($body['isError']);
        $this->assertStringContainsString('UI layout "Hud"', $body['text']);

        $this->command('save_ui_layout');
        [$body] = $this->command('load_ui_layout', ['name' => 'Hud']);
        $this->assertFalse($body['isError'], $body['text']);
        $this->assertFalse($this->page('GET', '/api/editor/state')['ui']['unsaved']);
    }

    public function test_unsaved_panel_layouts_are_protected(): void
    {
        [, $created] = $this->command('create_panel_layout', ['name' => 'Hud']);
        $this->assertSame(['panel'], $created['replaced']);
        $this->command('add_layout_element', ['id' => 'title']);

        [$body] = $this->command('create_panel_layout', ['name' => 'Menu']);
        $this->assertTrue($body['isError']);
        $this->assertStringContainsString('panel layout "Hud"', $body['text']);

        $this->command('save_panel_layout');
        [$body] = $this->command('load_panel_layout', ['name' => 'Hud']);
        $this->assertFalse($body['isError'], $body['text']);
        $this->assertFalse($this->page('GET', '/api/editor/state')['panel']['unsaved']);
    }

    public function test_the_project_is_not_switched_away_from_unsaved_work(): void
    {
        $this->command('load_scene', ['sceneName' => 'MainScene']);
        $this->command('create_entity', ['name' => 'Precious']);
        $other = $this->project.'/nested';
        File::makeDirectory($other);
        File::copy($this->project.'/phpolygon.project.json', $other.'/phpolygon.project.json');

        [$body] = $this->tool('editor_open_project', ['dir' => $other]);
        $this->assertTrue($body['isError']);

        [$body] = $this->tool('editor_open_project', ['dir' => $this->project]);
        $this->assertFalse($body['isError'], 'reopening the same project keeps the scene');
        $this->assertTrue($this->page('GET', '/api/editor/state')['scene']['unsaved']);

        [$body, $event] = $this->tool('editor_open_project', ['dir' => $other, 'discardUnsaved' => true]);
        $this->assertFalse($body['isError'], $body['text']);
        $this->assertTrue($event['project']);
        $this->assertNull($this->page('GET', '/api/editor/state')['scene']);
    }

    public function test_argument_text_reaches_the_command_untouched(): void
    {
        $this->command('load_scene', ['sceneName' => 'MainScene']);

        $this->command('create_entity', ['name' => ' spaced ']);

        $this->assertContains(' spaced ', array_column($this->page('GET', '/api/editor/state')['scene']['entities'], 'name'));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{0: array{text: string, isError: bool}, 1: array<string, mixed>|null}
     */
    private function command(string $command, array $arguments = []): array
    {
        return $this->tool('editor_command', ['command' => $command, 'arguments' => json_encode((object) $arguments)]);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{0: array{text: string, isError: bool}, 1: array<string, mixed>|null}
     */
    private function tool(string $tool, array $arguments = []): array
    {
        $response = $this->send('POST', '/api/editor/external', ['tool' => $tool, 'arguments' => (object) $arguments], true);
        $event = $response->headers->get('X-Vio-Event');

        return [json_decode((string) $response->getContent(), true), $event === null ? null : json_decode($event, true)];
    }

    /** @param array<string, mixed> $state */
    private function report(array $state): void
    {
        $revision = $this->page('GET', '/api/editor/state')['revision'];
        $this->page('POST', '/api/editor/ui-state', $state + ['revision' => $revision]);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function page(string $method, string $uri, array $body = []): array
    {
        return json_decode((string) $this->send($method, $uri, $body, false)->getContent(), true)['data'];
    }

    /** @param array<string, mixed> $body */
    private function send(string $method, string $uri, array $body, bool $bridge): Response
    {
        $request = Request::create($uri, $method, [], $this->cookies, [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], $method === 'GET' ? null : json_encode($body));
        if ($bridge) {
            $request->attributes->set('nativephp-vio.bridge', true);
        }
        $this->app->instance('request', $request);
        $response = $this->app->make(Kernel::class)->handle($request);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        foreach ($response->headers->getCookies() as $cookie) {
            $this->cookies[$cookie->getName()] = (string) $cookie->getValue();
        }

        return $response;
    }
}
