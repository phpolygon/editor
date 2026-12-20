<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Tests\Command;

use PHPolygon\Editor\Command\CreateEntityCommand;
use PHPolygon\Editor\Command\ListScenesCommand;
use PHPolygon\Editor\Command\LoadSceneCommand;
use PHPolygon\Editor\Command\SavePrefabCommand;
use PHPolygon\Editor\Command\SaveSceneCommand;
use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Project\ProjectAutoloader;
use PHPolygon\Editor\Project\ProjectManifest;
use PHPolygon\Editor\Registry\ComponentRegistry;
use PHPolygon\Editor\Registry\SystemRegistry;
use PHPolygon\Editor\Scene\SceneReader;
use PHPolygon\Editor\SceneDocument;
use PHPolygon\Scene\Transpiler\SceneTranspiler;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Saving must never damage a project: hand-written scenes stay as they are, a
 * loaded file is the file that gets written, and a scene that could not be read
 * completely is not written at all.
 */
class SceneSaveSafetyTest extends TestCase
{
    private string $projectDir;

    private string $namespace;

    private EditorContext $ctx;

    protected function setUp(): void
    {
        // A fresh namespace per test: PHP cannot unload the scene classes.
        $this->namespace = 'SaveSafety'.bin2hex(random_bytes(6));
        $this->projectDir = sys_get_temp_dir().'/phpolygon_save_'.$this->namespace;
        mkdir($this->projectDir.'/src/Scene', 0777, true);
        mkdir($this->projectDir.'/src/Component', 0777, true);

        $psr4 = [$this->namespace.'\\' => 'src/'];
        (new ProjectAutoloader)->register($this->projectDir, $psr4);
        $this->ctx = new EditorContext(
            manifest: new ProjectManifest('Test', '1.0.0', '*', 'src/Scene', 'assets', $psr4, ''),
            components: new ComponentRegistry,
            systems: new SystemRegistry,
            transpiler: new SceneTranspiler,
            projectDir: $this->projectDir,
        );
    }

    protected function tearDown(): void
    {
        $this->deleteTree($this->projectDir);
    }

    public function test_a_hand_written_scene_is_read_only_and_never_duplicated(): void
    {
        $source = $this->scene('WorldScene', 'world', <<<'PHP'
            for ($i = 0; $i < 3; $i++) {
                $builder->entity('Lamp_' . $i)->with(new Transform3D(position: new Vec3($i, 0, 0)));
            }
            PHP);

        $data = $this->load('WorldScene');
        $this->assertStringContainsString('read-only', $data['readOnly']);
        $this->assertCount(3, $data['entities']);

        (new CreateEntityCommand(['name' => 'Extra']))->execute($this->ctx);
        $this->assertSaveRefused('read-only');

        $this->assertSame($source, $this->read('WorldScene.php'));
        // A file named after the scene would declare WorldScene a second time.
        $this->assertSame(['WorldScene.php'], $this->sceneFiles());
        $this->assertTrue($this->ctx->getActiveDocument()?->isDirty());
    }

    public function test_the_origin_survives_the_session_round_trip(): void
    {
        $this->scene('WorldScene', 'world', '$builder->entity(\'A\' . \'B\');');
        $this->load('WorldScene');

        $state = $this->ctx->getActiveDocument()?->toState() ?? [];
        $this->ctx->activeDocument = SceneDocument::fromState($state);

        $this->assertSaveRefused('read-only');
        $this->assertSame(['WorldScene.php'], $this->sceneFiles());
    }

    public function test_a_declarative_scene_saves_into_its_own_file(): void
    {
        $this->scene('LevelScene', 'the_first_level', '$builder->entity(\'CameraRig\')->with(new Transform3D(position: new Vec3(0, 2, -5)));');

        $data = $this->load('LevelScene');
        $this->assertNull($data['readOnly']);

        (new CreateEntityCommand(['name' => 'Added']))->execute($this->ctx);
        $result = (new SaveSceneCommand)->execute($this->ctx);

        $this->assertSame('LevelScene.php', basename($result['saved']));
        $this->assertSame(['LevelScene.php'], $this->sceneFiles());
        $this->assertStringContainsString("'Added'", $this->read('LevelScene.php'));
        // What the editor wrote stays editable.
        (new CreateEntityCommand(['name' => 'More']))->execute($this->ctx);
        (new SaveSceneCommand)->execute($this->ctx);
        $this->assertStringContainsString("'More'", $this->read('LevelScene.php'));
    }

    public function test_an_unchanged_save_leaves_the_file_byte_for_byte(): void
    {
        $source = $this->scene('LevelScene', 'level', '$builder->entity(\'A\')->with(new Transform3D(position: new Vec3(1, 2, 3)));');
        $this->load('LevelScene');

        $this->assertTrue((new SaveSceneCommand)->execute($this->ctx)['unchanged']);
        $this->assertSame($source, $this->read('LevelScene.php'));
    }

    public function test_a_file_changed_on_disk_is_not_overwritten(): void
    {
        $this->scene('LevelScene', 'level', '$builder->entity(\'A\');');
        $this->load('LevelScene');
        file_put_contents($this->projectDir.'/src/Scene/LevelScene.php', '<?php // edited outside');

        (new CreateEntityCommand(['name' => 'B']))->execute($this->ctx);

        $this->assertSaveRefused('changed on disk');
        $this->assertSame('<?php // edited outside', $this->read('LevelScene.php'));
    }

    public function test_a_json_scene_named_differently_saves_into_the_loaded_file(): void
    {
        $original = "{\n  \"name\": \"code_city_terminals\",\n  \"meta\": {},\n  \"entities\": [\n    {\n      \"name\": \"T1\",\n      \"components\": []\n    }\n  ]\n}\n";
        $this->write('terminals.scene.json', $original);
        $this->load('terminals');

        (new SaveSceneCommand)->execute($this->ctx);
        $this->assertSame($original, $this->read('terminals.scene.json'));

        (new CreateEntityCommand(['name' => 'T2']))->execute($this->ctx);
        $result = (new SaveSceneCommand)->execute($this->ctx);

        $this->assertSame('terminals.scene.json', basename($result['saved']));
        $this->assertSame(['terminals.scene.json'], $this->sceneFiles());
        $saved = $this->read('terminals.scene.json');
        $this->assertStringContainsString("\n  \"meta\": {},\n", $saved);
        $this->assertStringContainsString('"T2"', $saved);
        $this->assertStringEndsWith("}\n", $saved);
    }

    public function test_components_that_cannot_be_read_are_reported_and_block_saving(): void
    {
        file_put_contents($this->projectDir.'/src/Component/Runtime.php', <<<PHP
            <?php
            namespace {$this->namespace}\\Component;
            final class Runtime extends \\PHPolygon\\ECS\\AbstractComponent {}
            PHP);
        $class = $this->namespace.'\\Component\\Runtime';
        $source = $this->scene('ParkScene', 'park', "\$builder->entity('Reeds')->with(new Transform3D())->with(new \\{$class}());");

        $data = $this->load('ParkScene');

        $this->assertSame([$class], array_column($data['skippedComponents'], 'component'));
        $this->assertCount(1, $data['entities'][0]['components']);
        $this->assertStringContainsString('Runtime', $data['readOnly']);
        $this->assertSaveRefused('could not be read');
        $this->assertSame($source, $this->read('ParkScene.php'));

        try {
            (new SavePrefabCommand(['entityName' => 'Reeds']))->execute($this->ctx);
            $this->fail('A prefab without the unread component was written');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('could not read', $e->getMessage());
        }
    }

    public function test_a_document_without_a_file_does_not_replace_hand_written_code(): void
    {
        $source = $this->scene('LevelScene', 'level', 'if (PHP_OS) { $builder->entity(\'A\'); }');
        $this->assertContains('LevelScene', (new ListScenesCommand)->execute($this->ctx)['scenes']);
        $this->ctx->setActiveDocument(new SceneDocument(['name' => 'level_scene', 'entities' => []]));

        $this->assertSaveRefused('exists');
        $this->assertSame($source, $this->read('LevelScene.php'));
    }

    public function test_no_second_file_is_written_for_a_class_that_exists(): void
    {
        $source = $this->scene('LevelScene', 'level', '$builder->entity(\'A\');');
        $this->ctx->setActiveDocument(new SceneDocument([
            'name' => 'other', '_scene' => $this->namespace.'\\Scene\\LevelScene', 'entities' => [],
        ]));

        $this->assertSaveRefused('already declares');
        $this->assertSame(['LevelScene.php'], $this->sceneFiles());
        $this->assertSame($source, $this->read('LevelScene.php'));
    }

    public function test_reading_a_scene_matches_the_engine_transpiler(): void
    {
        $this->scene('TreeScene', 'tree', '$builder->entity(\'Root\')->with(new Transform3D(position: new Vec3(1, 2, 3)))->persist()->tag(\'world\')'
            .'->child(\'Leaf\')->with(new Transform3D())->end();');
        $this->load('TreeScene');
        $class = $this->namespace.'\\Scene\\TreeScene';

        $this->assertEquals((new SceneTranspiler)->toArray(new $class), SceneReader::read(new $class)['data']);
    }

    public function test_a_json_scene_with_a_class_twin_writes_both_or_neither(): void
    {
        // Line endings of a Windows checkout.
        $this->write('CityScene.php', str_replace("\n", "\r\n", $this->scene('CityScene', 'city', '$builder->entity(\'A\');')));
        $data = (new SceneTranspiler)->toArray(new ($this->namespace.'\\Scene\\CityScene'));
        $this->write('CityScene.scene.json', (string) json_encode($data));

        $this->assertNull($this->load('CityScene')['readOnly']);
        (new CreateEntityCommand(['name' => 'B']))->execute($this->ctx);
        (new SaveSceneCommand)->execute($this->ctx);
        $this->assertStringContainsString("'B'", $this->read('CityScene.php'));
        $this->assertStringContainsString("\r\n", $this->read('CityScene.php'));
        $this->assertStringContainsString('"B"', $this->read('CityScene.scene.json'));

        // The class gets an entity the JSON does not have.
        $class = str_replace('$builder->entity(\'B\')', '$builder->entity(\'C\'); $builder->entity(\'B\')', $this->read('CityScene.php'));
        $this->write('CityScene.php', $class);
        $this->assertStringContainsString('no longer hold', (string) $this->load('CityScene')['readOnly']);
        (new CreateEntityCommand(['name' => 'D']))->execute($this->ctx);
        $this->assertSaveRefused('no longer hold');
        $this->assertSame($class, $this->read('CityScene.php'));
    }

    private function scene(string $class, string $name, string $body): string
    {
        $source = <<<PHP
            <?php

            declare(strict_types=1);

            namespace {$this->namespace}\\Scene;

            use PHPolygon\\Component\\Transform3D;
            use PHPolygon\\Math\\Vec3;
            use PHPolygon\\Scene\\Scene;
            use PHPolygon\\Scene\\SceneBuilder;

            class {$class} extends Scene
            {
                public function getName(): string
                {
                    return '{$name}';
                }

                public function build(SceneBuilder \$builder): void
                {
                    {$body}
                }
            }

            PHP;
        $this->write($class.'.php', $source);

        return $source;
    }

    /** @return array<string, mixed> */
    private function load(string $name): array
    {
        return (new LoadSceneCommand(['sceneName' => $name]))->execute($this->ctx);
    }

    private function assertSaveRefused(string $reason): void
    {
        try {
            (new SaveSceneCommand)->execute($this->ctx);
            $this->fail('The scene was saved');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($reason, $e->getMessage());
        }
    }

    private function write(string $file, string $content): void
    {
        file_put_contents($this->projectDir.'/src/Scene/'.$file, $content);
    }

    private function read(string $file): string
    {
        return (string) file_get_contents($this->projectDir.'/src/Scene/'.$file);
    }

    /** @return list<string> */
    private function sceneFiles(): array
    {
        return array_values(array_diff(scandir($this->projectDir.'/src/Scene') ?: [], ['.', '..']));
    }

    private function deleteTree(string $dir): void
    {
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
            $path = $dir.'/'.$entry;
            is_dir($path) ? $this->deleteTree($path) : unlink($path);
        }
        rmdir($dir);
    }
}
