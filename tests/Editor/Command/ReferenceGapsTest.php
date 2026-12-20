<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Tests\Command;

use PHPolygon\Component\SignalSwitch;
use PHPolygon\ECS\World;
use PHPolygon\Editor\Command\CreatePrefabClassCommand;
use PHPolygon\Editor\Command\FindEntitiesCommand;
use PHPolygon\Editor\Command\GetAssetRevisionCommand;
use PHPolygon\Editor\Command\GetComponentRevisionCommand;
use PHPolygon\Editor\Command\GetEntitiesCommand;
use PHPolygon\Editor\Command\LoadPrefabClassCommand;
use PHPolygon\Editor\Command\SaveTextureCommand;
use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Project\ProjectManifest;
use PHPolygon\Editor\Registry\ComponentRegistry;
use PHPolygon\Editor\Registry\SystemRegistry;
use PHPolygon\Editor\Scene\PrefabBaseline;
use PHPolygon\Editor\Scene\PrefabFlattener;
use PHPolygon\Editor\Scene\PrefabReferences;
use PHPolygon\Editor\SceneDocument;
use PHPolygon\Editor\Support\AssetConflict;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\Scene\Transpiler\SceneTranspiler;
use PHPUnit\Framework\TestCase;

/** Prefab classes with references, finding entities, and the overwrite guards. */
class ReferenceGapsTest extends TestCase
{
    private string $projectDir;

    private EditorContext $context;

    private string $namespace;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/phpolygon-editor-gaps-'.uniqid();
        mkdir($this->projectDir);
        // Each test declares its own class: PHP cannot reload one.
        $this->namespace = 'Gaps'.str_replace('.', '', uniqid('', true));

        $this->context = new EditorContext(
            manifest: new ProjectManifest('Test', '0.1.0', '*', 'src/Scene', 'assets', [$this->namespace.'\\' => 'src'], ''),
            components: new ComponentRegistry,
            systems: new SystemRegistry,
            transpiler: new SceneTranspiler,
            projectDir: $this->projectDir,
        );
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->projectDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->projectDir);
    }

    private function switchTo(?int $source): array
    {
        return ['_class' => SignalSwitch::class, 'channel' => 'on'] + ($source === null ? [] : ['source' => $source]);
    }

    /** A machine whose lamp listens to its lever, the lever to the machine, the machine to an outsider. */
    private function machine(): SceneDocument
    {
        $doc = new SceneDocument(['name' => 'gaps', 'entities' => [
            ['id' => 1, 'name' => 'Outside', 'components' => []],
            ['id' => 2, 'name' => 'Machine', 'components' => [$this->switchTo(3)], 'children' => [
                ['id' => 3, 'name' => 'Lever', 'components' => [$this->switchTo(2)]],
                ['id' => 4, 'name' => 'Lamp', 'components' => [$this->switchTo(3)]],
                ['id' => 5, 'name' => 'Stray', 'components' => [$this->switchTo(1)]],
            ]],
        ]]);
        $this->context->setActiveDocument($doc);

        return $doc;
    }

    public function test_a_prefab_class_expresses_the_references_between_its_parts(): void
    {
        $this->machine();
        $result = (new CreatePrefabClassCommand(['entityName' => 'Machine']))->execute($this->context);
        require $result['path'];

        $builder = new SceneBuilder;
        $first = $builder->prefab($result['class'], 'first');
        $builder->prefab($result['class'], 'second');
        $world = new World;
        $builder->materialize($world);
        $this->assertSame([], $builder->unresolvedReferences());

        // Declaration order: machine, lever, lamp, stray.
        $sources = [];
        foreach ($world->query(SignalSwitch::class) as $entity) {
            $sources[$entity->id] = $entity->get(SignalSwitch::class)->source;
        }
        $ids = array_keys($sources);
        $cleared = array_column($result['unresolvedReferences'], 'entity');
        foreach (array_chunk($ids, 4) as [$machine, $lever, $lamp, $stray]) {
            $this->assertSame($lever, $sources[$lamp]);
            $this->assertNull($sources[$stray]);
            if (PrefabReferences::reachesRoot($this->projectDir)) {
                $this->assertSame($lever, $sources[$machine]);
                $this->assertSame($machine, $sources[$lever]);
            } else {
                $this->assertNull($sources[$machine]);
                $this->assertNull($sources[$lever]);
            }
        }
        $this->assertSame(PrefabReferences::reachesRoot($this->projectDir) ? ['Stray'] : ['Machine', 'Lever', 'Stray'], $cleared);
        $this->assertNotNull($first);
    }

    public function test_the_projects_engine_decides_what_the_class_may_express(): void
    {
        $scene = $this->projectDir.'/vendor/phpolygon/phpolygon/src/Scene';
        mkdir($scene, 0o755, true);

        file_put_contents($scene.'/EntityDeclaration.php', '<?php // an older engine');
        $this->assertFalse(PrefabReferences::reachesRoot($this->projectDir));

        file_put_contents($scene.'/EntityDeclaration.php', '<?php function getPrefabSourceId() {}');
        $this->assertTrue(PrefabReferences::reachesRoot($this->projectDir));
    }

    public function test_opening_and_saving_the_prefab_again_changes_nothing(): void
    {
        $this->machine();
        $result = (new CreatePrefabClassCommand(['entityName' => 'Machine']))->execute($this->context);
        require $result['path'];

        $resave = function () use ($result): string {
            $session = (new LoadPrefabClassCommand(['class' => $result['class']]))->execute($this->context);
            (new CreatePrefabClassCommand([
                'entityName' => $session['entities'][0]['name'], 'className' => 'Machine', 'overwrite' => true,
            ]))->execute($this->context);

            return (string) file_get_contents($result['path']);
        };
        // The first round writes out the defaults; from then on nothing moves,
        // references included.
        $source = $resave();

        $this->assertStringContainsString('->sourceId(3)', $source);
        $this->assertStringContainsString('source: 3', $source);
        $this->assertSame($source, $resave());
    }

    public function test_an_instance_neither_inherits_nor_loses_reference_values(): void
    {
        $this->machine();
        $result = (new CreatePrefabClassCommand(['entityName' => 'Machine']))->execute($this->context);
        require $result['path'];

        $this->assertNull(PrefabBaseline::for($result['class'])[SignalSwitch::class]['source']);
        // An id of the scene that happens to equal the prefab's own stays an override.
        $stripped = PrefabBaseline::stripMatching([$this->switchTo(3)], $result['class']);
        $this->assertSame(3, $stripped[0]['source']);

        $flat = PrefabFlattener::flatten([['id' => 9, 'name' => 'A', 'prefab' => $result['class'], 'components' => []]]);
        [$lever, $lamp] = $flat['entities'][0]['children'];
        $this->assertSame($lever['id'], $lamp['components'][0]['source']);
        if (PrefabReferences::reachesRoot($this->projectDir)) {
            $this->assertSame(9, $lever['components'][0]['source']);
        }
    }

    public function test_every_entity_is_found_by_name_and_by_id(): void
    {
        $entities = [];
        for ($i = 0; $i < 30; $i++) {
            $entities[] = ['name' => "crate_wall_{$i}", 'components' => []];
        }
        $entities[] = ['name' => 'Base', 'components' => [], 'children' => [
            ['id' => 77, 'name' => 'Wall', 'components' => []],
        ]];
        $this->context->setActiveDocument(new SceneDocument(['name' => 'many', 'entities' => $entities]));
        $find = fn (array $args): array => (new FindEntitiesCommand($args))->execute($this->context);

        $found = $find(['search' => 'wall', 'limit' => 5]);
        $this->assertSame(31, $found['total']);
        $this->assertCount(5, $found['entities']);
        // The exact name leads however many longer ones come first.
        $this->assertSame(['name' => 'Wall', 'id' => 77], $found['entities'][0]);

        $this->assertSame([['name' => 'Wall', 'id' => 77]], $find(['ids' => [77, 999]])['entities']);

        $one = (new GetEntitiesCommand(['name' => 'Wall']))->execute($this->context);
        $this->assertSame(['Wall'], array_column($one['entities'], 'name'));
    }

    public function test_the_component_revision_follows_the_named_properties_only(): void
    {
        $doc = $this->machine();
        $revision = fn (): string => (new GetComponentRevisionCommand([
            'entity' => 'Lamp', 'components' => [SignalSwitch::class => ['source']],
        ]))->execute($this->context)['revision'];
        $before = $revision();

        $doc->updateProperty('Lamp', SignalSwitch::class, 'channel', 'off');
        $this->assertSame($before, $revision());

        $doc->updateProperty('Lamp', SignalSwitch::class, 'source', 'Stray');
        $this->assertNotSame($before, $revision());
    }

    public function test_a_texture_is_not_written_over_a_change_the_caller_has_not_seen(): void
    {
        $this->machine();
        $save = fn (string $bytes, ?string $expected): array => (new SaveTextureCommand([
            'name' => 'rock', 'data' => base64_encode($bytes),
        ] + ($expected === null ? [] : ['expectedRevision' => $expected])))->execute($this->context);

        $first = $save('one', 'absent');
        $this->assertSame($first['revision'], (new GetAssetRevisionCommand(['kind' => 'texture', 'name' => 'rock']))->execute($this->context)['revision']);
        file_put_contents($first['path'], 'from outside');

        $this->expectException(AssetConflict::class);
        $save('two', $first['revision']);
    }
}
