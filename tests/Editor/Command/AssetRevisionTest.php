<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Tests\Command;

use PHPolygon\Editor\Command\CommandInterface;
use PHPolygon\Editor\Command\GetAssetRevisionCommand;
use PHPolygon\Editor\Command\SaveAudioCommand;
use PHPolygon\Editor\Command\SaveMaterialCommand;
use PHPolygon\Editor\Command\SaveMeshCommand;
use PHPolygon\Editor\Command\SaveShaderCommand;
use PHPolygon\Editor\Command\SaveTerrainCommand;
use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Project\ProjectManifest;
use PHPolygon\Editor\Registry\ComponentRegistry;
use PHPolygon\Editor\Registry\SystemRegistry;
use PHPolygon\Editor\Support\AssetConflict;
use PHPolygon\Editor\Support\AssetRevision;
use PHPolygon\Scene\Transpiler\SceneTranspiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AssetRevisionTest extends TestCase
{
    private string $projectDir;

    private EditorContext $context;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/phpolygon-editor-revision-'.uniqid();
        mkdir($this->projectDir.'/assets', 0o755, true);

        $this->context = new EditorContext(
            manifest: new ProjectManifest('Test', '0.1.0', '*', 'src/Scene', 'assets', [], ''),
            components: new ComponentRegistry,
            systems: new SystemRegistry,
            transpiler: new SceneTranspiler,
            projectDir: $this->projectDir,
        );
    }

    protected function tearDown(): void
    {
        foreach (glob($this->projectDir.'/assets/*/*') ?: [] as $file) {
            unlink($file);
        }
        foreach (glob($this->projectDir.'/assets/*') ?: [] as $dir) {
            rmdir($dir);
        }
        rmdir($this->projectDir.'/assets');
        rmdir($this->projectDir);
    }

    /**
     * @return iterable<string, array{string, class-string<CommandInterface>, array<string, mixed>, array<string, mixed>, string}>
     */
    public static function assets(): iterable
    {
        $mesh = fn (float $x): array => ['name' => 'a b', 'raw' => ['vertices' => [$x, 0, 0], 'normals' => [], 'uvs' => [], 'indices' => []]];
        yield 'mesh' => ['mesh', SaveMeshCommand::class, $mesh(1), $mesh(2), 'meshes/a_b.mesh.json'];

        $material = fn (float $r): array => ['material' => ['id' => 'a b', 'roughness' => $r]];
        yield 'material' => ['material', SaveMaterialCommand::class, $material(0.1), $material(0.2), 'materials/a_b.material.json'];

        $shader = fn (string $f): array => ['name' => 'a b', 'vertex' => 'void main() {}', 'fragment' => $f];
        yield 'shader' => ['shader', SaveShaderCommand::class, $shader('// 1'), $shader('// 2'), 'shaders/a_b.frag.glsl'];

        $terrain = fn (int $chunk): array => ['name' => 'a b', 'gridWidth' => 3, 'gridDepth' => 3, 'chunkSize' => $chunk];
        yield 'terrain' => ['terrain', SaveTerrainCommand::class, $terrain(16), $terrain(32), 'terrains/a_b.terrain.json'];

        $audio = fn (string $bytes): array => ['name' => 'a b', 'data' => base64_encode($bytes)];
        yield 'audio' => ['audio', SaveAudioCommand::class, $audio('one'), $audio('two'), 'audio/a_b.wav'];
    }

    /**
     * @param  class-string<CommandInterface>  $command
     * @param  array<string, mixed>  $first
     * @param  array<string, mixed>  $second
     */
    #[DataProvider('assets')]
    public function test_a_save_does_not_run_over_a_change_the_writer_has_not_seen(
        string $kind,
        string $command,
        array $first,
        array $second,
        string $file,
    ): void {
        $this->assertSame(AssetRevision::ABSENT, $this->revision($kind));
        $saved = (new $command($first + ['expectedRevision' => AssetRevision::ABSENT]))->execute($this->context);
        $this->assertSame($this->revision($kind), $saved['revision']);

        file_put_contents($this->projectDir.'/assets/'.$file, "\n", FILE_APPEND);
        $onDisk = file_get_contents($this->projectDir.'/assets/'.$file);

        foreach ([AssetRevision::ABSENT, $saved['revision']] as $stale) {
            try {
                (new $command($second + ['expectedRevision' => $stale]))->execute($this->context);
                $this->fail('Overwrote an unseen change');
            } catch (AssetConflict) {
                $this->assertSame($onDisk, file_get_contents($this->projectDir.'/assets/'.$file));
            }
        }

        (new $command($second + ['expectedRevision' => $this->revision($kind)]))->execute($this->context);
        $this->assertNotSame($onDisk, file_get_contents($this->projectDir.'/assets/'.$file));
        // Without the argument nothing is checked, as before.
        (new $command($first))->execute($this->context);
    }

    private function revision(string $kind): string
    {
        return (new GetAssetRevisionCommand(['kind' => $kind, 'name' => 'a b']))->execute($this->context)['revision'];
    }
}
