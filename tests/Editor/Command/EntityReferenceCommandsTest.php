<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Tests\Command;

use PHPolygon\Component\SignalSwitch;
use PHPolygon\Editor\Command\GetEntityHierarchyCommand;
use PHPolygon\Editor\Command\LoadSceneCommand;
use PHPolygon\Editor\Command\SaveSceneCommand;
use PHPolygon\Editor\Command\UpdatePropertyCommand;
use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Project\ProjectManifest;
use PHPolygon\Editor\Registry\ComponentRegistry;
use PHPolygon\Editor\Registry\SystemRegistry;
use PHPolygon\Editor\SceneDocument;
use PHPolygon\Scene\Transpiler\SceneTranspiler;
use PHPUnit\Framework\TestCase;

/** The path the app takes: set by command, read back, save, load. */
class EntityReferenceCommandsTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/phpolygon-editor-refcmd-'.uniqid();
        mkdir($this->projectDir.'/src/Scene', 0o755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->projectDir.'/src/Scene/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->projectDir.'/src/Scene');
        rmdir($this->projectDir.'/src');
        rmdir($this->projectDir);
    }

    public function test_a_picked_reference_is_listed_saved_and_loaded(): void
    {
        $context = new EditorContext(
            manifest: new ProjectManifest('Test', '0.1.0', '*', 'src/Scene', 'assets', ['RefCommands\\' => 'src'], ''),
            components: new ComponentRegistry,
            systems: new SystemRegistry,
            transpiler: new SceneTranspiler,
            projectDir: $this->projectDir,
        );
        $name = 'RefCommandScene'.str_replace('.', '', uniqid('', true));
        $context->setActiveDocument(new SceneDocument([
            'name' => $name,
            '_scene' => 'RefCommands\\Scene\\'.$name,
            'entities' => [
                ['name' => 'Lever', 'components' => []],
                ['name' => 'Lamp', 'components' => [['_class' => SignalSwitch::class, 'channel' => 'on']]],
            ],
        ]));

        (new UpdatePropertyCommand([
            'entity' => 'Lamp', 'component' => SignalSwitch::class, 'property' => 'source', 'value' => 'Lever',
        ]))->execute($context);

        // What the inspector reads back to name the picked entity.
        [$lever, $lamp] = (new GetEntityHierarchyCommand)->execute($context)['entities'];
        $this->assertIsInt($lever['id']);
        $this->assertSame($lever['id'], $lamp['components'][0]['properties']['source']);

        $saved = (new SaveSceneCommand)->execute($context);
        $this->assertEmpty($saved['warning']);

        [$lever, $lamp] = (new LoadSceneCommand(['sceneName' => $name]))->execute($context)['entities'];
        $this->assertIsInt($lever['id']);
        $this->assertSame($lever['id'], $lamp['components'][0]['properties']['source']);
    }

    public function test_loading_two_instances_of_a_prefab_leaves_the_scene_ids_alone(): void
    {
        $name = 'RefRigScene'.str_replace('.', '', uniqid('', true));
        file_put_contents($this->projectDir.'/src/Scene/'.$name.'.php', <<<PHP
<?php
namespace RefCommands\\Scene;
use PHPolygon\\Component\\SignalSwitch;
use PHPolygon\\Editor\\Tests\\Command\\FlattenedRig;
use PHPolygon\\Scene\\Scene;
use PHPolygon\\Scene\\SceneBuilder;
class {$name} extends Scene {
    public function getName(): string { return 'rigs'; }
    public function build(SceneBuilder \$builder): void {
        \$builder->beginDocument();
        \$builder->entity('Lever')->sourceId(7);
        \$builder->entity('Lamp')->with(new SignalSwitch(source: 7));
        \$builder->prefabInstance(new FlattenedRig, 'A');
        \$builder->prefabInstance(new FlattenedRig, 'B');
        \$builder->endDocument();
    }
}
PHP);
        $context = new EditorContext(
            manifest: new ProjectManifest('Test', '0.1.0', '*', 'src/Scene', 'assets', ['RefCommands\\' => 'src'], ''),
            components: new ComponentRegistry,
            systems: new SystemRegistry,
            transpiler: new SceneTranspiler,
            projectDir: $this->projectDir,
        );

        $entities = (new LoadSceneCommand(['sceneName' => $name]))->execute($context)['entities'];

        $this->assertCount(4, $entities);
        $this->assertSame(7, $entities[0]['id']);
        $this->assertSame(7, $entities[1]['components'][0]['properties']['source']);
    }
}
