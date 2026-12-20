<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Tests\Command;

use PHPolygon\Editor\Command\GetEntitiesCommand;
use PHPolygon\Editor\Command\GetEntityHierarchyCommand;
use PHPolygon\Editor\Command\GetMeshesCommand;
use PHPolygon\Editor\Command\GetSceneInstancesCommand;
use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Project\ProjectManifest;
use PHPolygon\Editor\Registry\ComponentRegistry;
use PHPolygon\Editor\Registry\SystemRegistry;
use PHPolygon\Editor\Scene\LargeScene;
use PHPolygon\Editor\SceneDocument;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Scene\Transpiler\SceneTranspiler;
use PHPUnit\Framework\TestCase;

class LargeSceneTest extends TestCase
{
    private EditorContext $ctx;

    protected function setUp(): void
    {
        $this->ctx = new EditorContext(
            manifest: new ProjectManifest('Test', '1.0.0', '*', 'src/Scene', 'assets', [], ''),
            components: new ComponentRegistry,
            systems: new SystemRegistry,
            transpiler: new SceneTranspiler,
            projectDir: sys_get_temp_dir().'/phpolygon_large_'.bin2hex(random_bytes(6)),
        );
    }

    protected function tearDown(): void
    {
        MeshRegistry::clear();
    }

    public function test_a_large_scene_is_listed_page_by_page(): void
    {
        $entities = [];
        for ($i = 0; $i <= LargeScene::LIMIT; $i++) {
            $entities[] = ['name' => "Block_{$i}", 'components' => []];
        }
        $this->ctx->setActiveDocument(new SceneDocument(['name' => 'world', 'entities' => $entities]));

        $hierarchy = (new GetEntityHierarchyCommand)->execute($this->ctx);
        $this->assertTrue($hierarchy['truncated']);
        $this->assertSame(LargeScene::LIMIT + 1, $hierarchy['entityCount']);
        $this->assertCount(LargeScene::PAGE, $hierarchy['entities']);

        $found = (new GetEntitiesCommand(['search' => 'block_19999']))->execute($this->ctx);
        $this->assertSame(1, $found['total']);
        $this->assertSame('Block_19999', $found['entities'][0]['name']);
    }

    public function test_instances_carry_world_transforms_grouped_by_mesh(): void
    {
        $transform = fn (float $x) => ['_class' => 'PHPolygon\\Component\\Transform3D', 'position' => ['x' => $x, 'y' => 0, 'z' => 0]];
        $mesh = ['_class' => 'PHPolygon\\Component\\MeshRenderer', 'meshId' => 'box', 'materialId' => 'stone'];
        $quarterTurn = ['x' => 0, 'y' => sin(M_PI / 4), 'z' => 0, 'w' => cos(M_PI / 4)];
        $this->ctx->setActiveDocument(new SceneDocument(['name' => 'world', 'entities' => [[
            'name' => 'Parent',
            'components' => [$transform(10) + ['rotation' => $quarterTurn, 'scale' => ['x' => 2, 'y' => 2, 'z' => 2]]],
            'children' => [['name' => 'Child', 'components' => [$transform(1), $mesh]]],
        ]]]));

        $groups = (new GetSceneInstancesCommand)->execute($this->ctx)['groups'];

        $this->assertCount(1, $groups);
        $this->assertSame(['box', 'stone', 1], [$groups[0]['meshId'], $groups[0]['materialId'], $groups[0]['count']]);
        $values = array_values(unpack('g10', base64_decode($groups[0]['transforms'])));
        // The child's +x offset, scaled by 2 and turned a quarter around y, points to -z.
        foreach ([10, 0, -2, 0, sin(M_PI / 4), 0, cos(M_PI / 4), 2, 2, 2] as $i => $expected) {
            $this->assertEqualsWithDelta($expected, $values[$i], 1e-5, "value {$i}");
        }
    }

    public function test_meshes_can_be_fetched_packed_and_by_id(): void
    {
        MeshRegistry::register('one', BoxMesh::generate(1, 1, 1));
        MeshRegistry::register('two', BoxMesh::generate(2, 2, 2));

        $meshes = (new GetMeshesCommand(['ids' => ['two'], 'encoding' => 'base64']))->execute($this->ctx)['meshes'];

        $this->assertCount(1, $meshes);
        $this->assertSame(
            array_map(floatval(...), MeshRegistry::get('two')->vertices),
            array_values(unpack('g*', base64_decode($meshes[0]['vertices']))),
        );
    }
}
