<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A long-lived editor process must follow the project code on disk, although PHP
 * cannot redeclare a class. Every project here uses the SAME class names.
 */
class ProjectCodeReloadTest extends TestCase
{
    private const SCENE = 'Twin\\Scene\\MainScene';

    private const MARKER = 'Twin\\Component\\Marker';

    private const PREFAB = 'Twin\\Prefab\\Lamp';

    private string $work;

    /** @var resource|null */
    private $server = null;

    /** @var array<int, resource> */
    private array $pipes = [];

    private int $id = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->work = str_replace('\\', '/', sys_get_temp_dir()).'/editor-reload-'.bin2hex(random_bytes(5));
        mkdir($this->work.'/bridge', 0777, true);
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            fclose($this->pipes[0]);
            fclose($this->pipes[1]);
            proc_close($this->server);
        }
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->work, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->work);
        parent::tearDown();
    }

    #[Test]
    public function a_second_project_with_the_same_class_names_shows_and_saves_its_own_content(): void
    {
        $a = $this->project('a', 'A');
        $b = $this->project('b', 'B');
        $this->start();

        $this->open($a);
        $this->assertSame(['CameraA', 'A-default'], $this->sceneContent());
        $untouched = $this->filesOf($a);

        $this->open($b);
        $this->assertSame(['MainScene'], $this->command('list_scenes')['scenes']);
        $this->assertSame(['CameraB', 'B-default'], $this->sceneContent());
        $this->assertSame('B-default', $this->markerDefault());
        $this->assertSame('B-prefab', $this->prefabLabel());

        $this->command('load_scene', ['sceneName' => 'MainScene']);
        $this->command('create_entity', ['name' => 'AddedInB']);
        $this->assertTrue($this->editorStatus()['activeScene']['unsaved']);
        $this->command('undo');
        $this->command('redo');
        $this->command('save_scene');

        $saved = file_get_contents($b.'/src/Scene/MainScene.php');
        $this->assertStringContainsString('CameraB', $saved);
        $this->assertStringContainsString('AddedInB', $saved);
        $this->assertStringNotContainsString('CameraA', $saved);
        $this->assertFalse($this->editorStatus()['activeScene']['unsaved']);
        $this->assertSame($untouched, $this->filesOf($a));

        $this->open($a);
        $this->assertSame(['CameraA', 'A-default'], $this->sceneContent());
    }

    #[Test]
    public function files_changed_on_disk_are_loaded_again(): void
    {
        $dir = $this->project('a', 'A');
        $this->start();
        $this->open($dir);
        $this->assertSame(['CameraA', 'A-default'], $this->sceneContent());
        $this->assertSame('A-prefab', $this->prefabLabel());

        // The scene alone, as an editor save or an IDE would change it.
        $this->change($dir.'/src/Scene/MainScene.php', "'CameraA'", "'CameraChanged'");
        $this->assertSame(['CameraChanged', 'A-default'], $this->sceneContent());
        $this->command('save_scene');
        $this->assertStringContainsString('CameraChanged', file_get_contents($dir.'/src/Scene/MainScene.php'));

        $this->change($dir.'/src/Component/Marker.php', 'A-default', 'changed-default');
        $this->assertSame('changed-default', $this->markerDefault());

        $this->change($dir.'/src/Prefab/Lamp.php', 'A-prefab', 'changed-prefab');
        $this->assertSame('changed-prefab', $this->prefabLabel());
    }

    #[Test]
    public function a_fatal_error_in_changed_code_is_reported_and_the_server_survives(): void
    {
        $dir = $this->project('a', 'A');
        $this->start();
        $this->open($dir);
        $this->sceneContent();

        $marker = $dir.'/src/Component/Marker.php';
        $working = file_get_contents($marker);
        // Compiles to a fatal error, which no try/catch can stop.
        $this->change($marker, '#[Property]', 'public function x(): void {} public function x(): void {} #[Property]');
        $result = $this->request('tools/call', ['name' => 'editor_command', 'arguments' => [
            'command' => 'load_scene', 'arguments' => '{"sceneName":"MainScene"}',
        ]]);
        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('Cannot redeclare', $result['content'][0]['text']);

        file_put_contents($marker, $working);
        $this->assertSame(['CameraA', 'A-default'], $this->sceneContent());
    }

    #[Test]
    public function the_window_never_saves_the_previous_project_into_the_next_one(): void
    {
        $a = $this->project('a', 'A');
        $b = $this->project('b', 'B');
        $before = $this->filesOf($b);

        $this->postJson('/api/editor/project/open', ['dir' => $a])->assertOk();
        $this->postJson('/api/editor/command', ['command' => 'load_scene', 'args' => ['sceneName' => 'MainScene']])->assertOk();

        $opened = $this->postJson('/api/editor/project/open', ['dir' => $b])->assertOk();
        $this->postJson('/api/editor/command', ['command' => 'save_scene'])->assertStatus(422);
        $this->assertSame($before, $this->filesOf($b));

        $loaded = $this->postJson('/api/editor/command', ['command' => 'load_scene', 'args' => ['sceneName' => 'MainScene']]);
        $this->assertSame('CameraB', $loaded->assertOk()->json('data.entities.0.name'));
        $this->assertSame('B-default', $opened->json('data.components')[self::MARKER]['properties'][0]['default']);
    }

    private function project(string $folder, string $tag): string
    {
        $dir = $this->work.'/'.$folder;
        foreach (['Scene', 'Component', 'Prefab'] as $sub) {
            mkdir("$dir/src/$sub", 0777, true);
        }
        file_put_contents("$dir/phpolygon.project.json", json_encode([
            'name' => "Twin $tag", 'version' => '1.0.0', 'engineVersion' => '*', 'scenesPath' => 'src/Scene',
            'assetsPath' => 'assets', 'psr4Roots' => ['Twin\\' => 'src/'], 'entryScene' => 'MainScene',
        ]));
        file_put_contents("$dir/src/Component/Marker.php", <<<PHP
            <?php
            namespace Twin\\Component;
            use PHPolygon\\ECS\\AbstractComponent;
            use PHPolygon\\ECS\\Attribute\\Property;
            use PHPolygon\\ECS\\Attribute\\Serializable;
            #[Serializable]
            class Marker extends AbstractComponent
            {
                #[Property]
                public string \$label;

                public function __construct(string \$label = '$tag-default')
                {
                    \$this->label = \$label;
                }
            }
            PHP);
        file_put_contents("$dir/src/Scene/MainScene.php", <<<PHP
            <?php
            namespace Twin\\Scene;
            use PHPolygon\\Scene\\Scene;
            use PHPolygon\\Scene\\SceneBuilder;
            use Twin\\Component\\Marker;
            class MainScene extends Scene
            {
                public function getName(): string
                {
                    return 'MainScene';
                }

                public function build(SceneBuilder \$builder): void
                {
                    \$builder->entity('Camera$tag')->with(new Marker());
                }
            }
            PHP);
        file_put_contents("$dir/src/Prefab/Lamp.php", <<<PHP
            <?php
            namespace Twin\\Prefab;
            use PHPolygon\\Scene\\AbstractPrefab;
            use PHPolygon\\Scene\\EntityDeclaration;
            use PHPolygon\\Scene\\SceneBuilder;
            use Twin\\Component\\Marker;
            class Lamp extends AbstractPrefab
            {
                public static function getName(): string
                {
                    return 'Lamp';
                }

                public function build(SceneBuilder \$builder): EntityDeclaration
                {
                    return \$builder->entity('Lamp')->with(new Marker('$tag-prefab'));
                }
            }
            PHP);

        return $dir;
    }

    private function change(string $file, string $from, string $to): void
    {
        file_put_contents($file, str_replace($from, $to, file_get_contents($file)));
    }

    /** @return array<string, string> */
    private function filesOf(string $dir): array
    {
        $files = [];
        foreach (['Scene/MainScene', 'Component/Marker', 'Prefab/Lamp'] as $name) {
            $files[$name] = file_get_contents("$dir/src/$name.php");
        }

        return $files;
    }

    private function start(): void
    {
        $env = ['NATIVEPHP_VIO_BRIDGE_DIR' => $this->work.'/bridge', 'EDITOR_MCP_WINDOW' => 'false'] + getenv();
        $this->server = proc_open(
            [PHP_BINARY, base_path('artisan'), 'mcp:start', 'editor'],
            [['pipe', 'r'], ['pipe', 'w'], ['file', $this->work.'/server.err', 'w']],
            $this->pipes,
            base_path(),
            $env,
        );
        $this->request('initialize', [
            'protocolVersion' => '2025-06-18', 'capabilities' => (object) [],
            'clientInfo' => ['name' => 'test', 'version' => '1'],
        ]);
    }

    /** @return array<string, mixed> */
    private function request(string $method, array $params): array
    {
        fwrite($this->pipes[0], json_encode(['jsonrpc' => '2.0', 'id' => ++$this->id, 'method' => $method, 'params' => $params])."\n");
        fflush($this->pipes[0]);
        $output = '';
        while (($line = fgets($this->pipes[1])) !== false) {
            $message = json_decode($line, true);
            if (($message['id'] ?? null) === $this->id) {
                return $message['result'] ?? $this->fail("$method: $line");
            }
            $output .= $line;
        }
        $this->fail("The MCP server died during $method ".json_encode($params)."\n".$output.file_get_contents($this->work.'/server.err'));
    }

    /** @return array<string, mixed> */
    private function tool(string $name, array $arguments = []): array
    {
        $result = $this->request('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        $text = $result['content'][0]['text'] ?? '';
        $this->assertFalse($result['isError'] ?? false, "$name: $text");

        return (array) json_decode($text, true);
    }

    private function open(string $dir): void
    {
        $this->tool('editor_open_project', ['dir' => $dir]);
    }

    /** @return array<string, mixed> */
    private function command(string $command, array $arguments = []): array
    {
        return $this->tool('editor_command', ['command' => $command, 'arguments' => json_encode((object) $arguments)]);
    }

    /** @return array<string, mixed> */
    private function editorStatus(): array
    {
        return $this->tool('editor_status');
    }

    /** @return array{string, string} the first entity and its marker label */
    private function sceneContent(): array
    {
        $entity = $this->command('load_scene', ['sceneName' => 'MainScene'])['entities'][0];
        $this->assertSame(self::MARKER, $entity['components'][0]['_class'], self::SCENE);

        return [$entity['name'], $entity['components'][0]['properties']['label']];
    }

    private function markerDefault(): string
    {
        $schema = $this->command('get_component_schema', ['className' => self::MARKER]);

        return ($schema['schema'] ?? $schema)['properties'][0]['default'];
    }

    private function prefabLabel(): string
    {
        $prefab = $this->command('load_prefab_class', ['class' => self::PREFAB]);

        return $prefab['entities'][0]['components'][0]['properties']['label'];
    }
}
