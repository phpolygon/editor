<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Tests\Command;

use PHPolygon\Component\NameTag;
use PHPolygon\Component\RouteFollower;
use PHPolygon\Component\SignalSwitch;
use PHPolygon\Component\SquadMember;
use PHPolygon\Component\Transform2D;
use PHPolygon\Component\Transform3D;
use PHPolygon\Component\TransportRun;
use PHPolygon\ECS\World;
use PHPolygon\Editor\Command\SavePrefabCommand;
use PHPolygon\Editor\Command\SpawnPrefabCommand;
use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Inspector\InspectorMetadataExtractor;
use PHPolygon\Editor\Project\ProjectManifest;
use PHPolygon\Editor\Registry\ComponentRegistry;
use PHPolygon\Editor\Registry\SystemRegistry;
use PHPolygon\Editor\Scene\PrefabFlattener;
use PHPolygon\Editor\Scene\SceneReader;
use PHPolygon\Editor\SceneDocument;
use PHPolygon\Scene\PrefabRegistry;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\Scene\Transpiler\JsonSceneLoader;
use PHPolygon\Scene\Transpiler\SceneTranspiler;
use PHPUnit\Framework\TestCase;

class EntityReferenceTest extends TestCase
{
    private string $projectDir;

    private EditorContext $context;

    private SceneDocument $doc;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/phpolygon-editor-refs-'.uniqid();
        mkdir($this->projectDir.'/assets', 0o755, true);

        $this->context = new EditorContext(
            manifest: new ProjectManifest('Test', '0.1.0', '*', 'src/Scene', 'assets', [], ''),
            components: new ComponentRegistry,
            systems: new SystemRegistry,
            transpiler: new SceneTranspiler,
            projectDir: $this->projectDir,
        );

        $this->doc = new SceneDocument(['name' => 'refs', 'entities' => [
            ['name' => 'Lever', 'components' => []],
            ['name' => 'Machine', 'components' => [], 'children' => [
                ['name' => 'Lamp', 'components' => [['_class' => SignalSwitch::class, 'channel' => 'on']]],
                ['name' => 'Motor', 'components' => []],
            ]],
            ['name' => 'Belt', 'components' => [['_class' => TransportRun::class]]],
        ]]);
        $this->context->setActiveDocument($this->doc);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->projectDir.'/assets/prefabs/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->projectDir.'/assets/prefabs')) {
            rmdir($this->projectDir.'/assets/prefabs');
        }
        rmdir($this->projectDir.'/assets');
        rmdir($this->projectDir);
    }

    private function set(string $entity, string $class, string $property, mixed $value): void
    {
        $this->doc->updateProperty($entity, $class, $property, $value);
    }

    private function value(string $entity, string $property, int $component = 0): mixed
    {
        return $this->doc->getEntity($entity)['components'][$component][$property] ?? null;
    }

    private function id(string $entity): ?int
    {
        return $this->doc->getEntity($entity)['id'] ?? null;
    }

    public function test_setting_a_reference_gives_the_target_an_id(): void
    {
        $this->set('Lamp', SignalSwitch::class, 'source', 'Lever');
        $this->set('Belt', TransportRun::class, 'items', ['Motor', 0, 'Lever']);

        $this->assertNotNull($this->id('Lever'));
        $this->assertNotSame($this->id('Lever'), $this->id('Motor'));
        $this->assertSame($this->id('Lever'), $this->value('Lamp', 'source'));
        $this->assertSame([$this->id('Motor'), 0, $this->id('Lever')], $this->value('Belt', 'items'));

        $this->doc->undo();
        $this->assertNull($this->id('Motor'));
    }

    public function test_a_reference_to_nothing_is_refused_without_an_undo_step(): void
    {
        foreach (['Ghost', 99] as $target) {
            try {
                $this->set('Lamp', SignalSwitch::class, 'source', $target);
                $this->fail('Accepted a reference to nothing');
            } catch (\RuntimeException) {
                $this->assertFalse($this->doc->canUndo());
            }
        }
    }

    public function test_a_duplicate_gets_new_ids_and_its_references_follow(): void
    {
        $this->set('Lamp', SignalSwitch::class, 'source', 'Motor');
        $this->set('Belt', TransportRun::class, 'items', ['Lever']);

        [$machine, $belt, $lever] = $this->doc->duplicateEntities(['Machine', 'Belt', 'Lever']);

        $copy = $this->doc->getEntity($machine)['children'];
        $this->assertNotSame($this->id('Motor'), $copy[1]['id']);
        $this->assertSame($copy[1]['id'], $copy[0]['components'][0]['source']);
        $this->assertSame([$this->id($lever)], $this->value($belt, 'items'));
        $this->assertNotSame($this->id('Lever'), $this->id($lever));
        // The originals are untouched.
        $this->assertSame($this->id('Motor'), $this->value('Lamp', 'source'));
    }

    public function test_a_duplicate_keeps_references_that_leave_the_copy(): void
    {
        $this->set('Lamp', SignalSwitch::class, 'source', 'Lever');

        [$copy] = $this->doc->duplicateEntities(['Machine']);

        $this->assertSame($this->id('Lever'), $this->doc->getEntity($copy)['children'][0]['components'][0]['source']);
    }

    public function test_deleting_an_entity_clears_references_to_it_and_its_children(): void
    {
        $this->set('Lamp', SignalSwitch::class, 'source', 'Lever');
        $this->set('Belt', TransportRun::class, 'items', ['Motor', 'Lever']);

        $this->doc->removeEntity('Machine');
        // TransportRun's list is positional: the slot stays, empty.
        $this->assertSame([0, $this->id('Lever')], $this->value('Belt', 'items'));

        $this->doc->undo();
        $this->doc->removeEntity('Lever');
        $this->assertNull($this->value('Lamp', 'source'));
    }

    public function test_renaming_a_numbered_entity_keeps_its_id(): void
    {
        $doc = new SceneDocument(['name' => 'old', 'entities' => [
            ['name' => 'entity_7', 'components' => []],
            ['name' => 'Lamp', 'components' => [['_class' => SignalSwitch::class, 'source' => 7]]],
        ]]);

        $doc->renameEntity('entity_7', 'Lever');

        $this->assertSame(7, $doc->getEntity('Lever')['id']);
    }

    public function test_a_prefab_drops_and_reports_references_that_leave_it(): void
    {
        $this->set('Lamp', SignalSwitch::class, 'source', 'Lever');
        $this->doc->addComponent('Motor', RouteFollower::class);
        $this->set('Motor', RouteFollower::class, 'source', 'Lamp');

        $saved = (new SavePrefabCommand(['entityName' => 'Machine']))->execute($this->context);

        $this->assertSame([[
            'entity' => 'Lamp', 'component' => SignalSwitch::class, 'property' => 'source', 'target' => 'Lever',
        ]], $saved['unresolvedReferences']);

        // Spawned twice, each copy refers to its own lamp.
        $lamps = [];
        foreach ([1, 2] as $ignored) {
            $spawned = (new SpawnPrefabCommand(['path' => $saved['relativePath']]))->execute($this->context);
            [$lamp, $motor] = $this->doc->getEntity($spawned['spawned'])['children'];
            $this->assertNull($lamp['components'][0]['source']);
            $this->assertSame($lamp['id'], $motor['components'][0]['source']);
            $this->assertSame([], $spawned['unresolvedReferences']);
            $lamps[] = $lamp['id'];
        }
        $this->assertNotSame($lamps[0], $lamps[1]);
        $this->assertNotContains($this->id('Lamp'), $lamps);
    }

    public function test_flattening_keeps_the_instance_id(): void
    {
        $flat = PrefabFlattener::flatten([
            ['id' => 4, 'name' => 'Crate', 'prefab' => FlattenedCrate::class, 'components' => []],
        ]);

        $this->assertSame(1, $flat['expanded']);
        $this->assertSame(4, $flat['entities'][0]['id']);
    }

    public function test_flattening_gives_each_expansion_its_own_ids(): void
    {
        $flat = PrefabFlattener::flatten([
            ['id' => 4, 'name' => 'A', 'prefab' => FlattenedRig::class, 'components' => []],
            ['name' => 'B', 'prefab' => FlattenedRig::class, 'components' => []],
        ]);

        $ids = [];
        foreach ($flat['entities'] as $rig) {
            [$lever, $lamp] = $rig['children'];
            $this->assertSame($lever['id'], $lamp['components'][0]['source']);
            $ids[] = $lever['id'];
        }
        $this->assertNotSame($ids[0], $ids[1]);
        $this->assertNotContains(4, $ids);
    }

    public function test_references_survive_the_generated_scene_and_the_json_loader(): void
    {
        $this->doc->addComponent('Motor', SquadMember::class);
        $this->set('Lamp', SignalSwitch::class, 'source', 'Lever');
        $this->set('Motor', SquadMember::class, 'leaderId', 'Belt');

        $name = 'RefScene'.str_replace('.', '', uniqid('', true));
        $data = $this->doc->toArray() + ['_version' => 1, '_scene' => 'RefTests\\'.$name];
        $file = $this->projectDir.'/scene.php';
        file_put_contents($file, $this->context->transpiler->fromArray($data));
        require $file;
        unlink($file);

        $class = 'RefTests\\'.$name;
        $document = new SceneDocument(SceneReader::read(new $class)['data']);
        $lever = $document->getEntity('Lever') ?? [];
        $lamp = $document->getEntity('Machine')['children'][0];
        $this->assertSame($lever['id'], $lamp['components'][0]['source']);

        // What the engine does with the JSON form: every reference resolves.
        $builder = new SceneBuilder;
        (new JsonSceneLoader)->load($builder, ['entities' => [$lever, $lamp]], new PrefabRegistry);
        $world = new World;
        $entities = $builder->materialize($world);

        $this->assertSame([], $builder->unresolvedReferences());
        $source = $world->getComponent($entities['Lamp'], SignalSwitch::class)->source;
        $this->assertSame($entities['Lever'], $source);
        $this->assertSame('Lever', $world->getComponent($source, NameTag::class)->name);
    }

    public function test_the_inspector_learns_which_properties_are_references(): void
    {
        $properties = [];
        foreach ((new InspectorMetadataExtractor)->extract(TransportRun::class)->toArray()['properties'] as $property) {
            $properties[$property['name']] = $property;
        }

        $this->assertSame('array', $properties['items']['type']);
        $this->assertTrue($properties['items']['entityRef']);
        $this->assertTrue($properties['items']['positional']);

        foreach ([Transform2D::class, Transform3D::class] as $transform) {
            foreach ((new InspectorMetadataExtractor)->extract($transform)->toArray()['properties'] as $property) {
                $this->assertArrayNotHasKey('entityRef', $property, $property['name']);
            }
        }
    }
}
