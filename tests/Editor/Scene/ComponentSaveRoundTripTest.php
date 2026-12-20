<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Tests\Scene;

use PHPolygon\Component\RouteFollower;
use PHPolygon\Component\SignalTrack;
use PHPolygon\Component\Transform3D;
use PHPolygon\Component\TransportRun;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;
use PHPolygon\ECS\ComponentInterface;
use PHPolygon\ECS\Serializer\AttributeSerializer;
use PHPolygon\Editor\Command\SaveSceneCommand;
use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Project\ProjectManifest;
use PHPolygon\Editor\Registry\ComponentRegistry;
use PHPolygon\Editor\Registry\SystemRegistry;
use PHPolygon\Editor\Scene\PrefabClassGenerator;
use PHPolygon\Editor\Scene\SceneRoundTripCheck;
use PHPolygon\Editor\SceneDocument;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Rect;
use PHPolygon\Math\Vec2;
use PHPolygon\Math\Vec3;
use PHPolygon\Math\Vec4;
use PHPolygon\Rendering\Color;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\Scene\Transpiler\SceneTranspiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;

/**
 * Saving must not lose values, for any engine component.
 *
 * The prefab path is the editor's own generator and has to be exact. The scene
 * path is the installed engine's: there the editor has to either save every
 * value or refuse, whichever engine version is installed.
 */
class ComponentSaveRoundTripTest extends TestCase
{
    /** Components engine 0.178.0 cannot write to a PHP scene. */
    private const BROKEN_IN_SOME_ENGINES = [RouteFollower::class, SignalTrack::class, TransportRun::class];

    /** Values a constructor validates, clamps or normalises, or that `@var` alone does not describe. */
    private const VALUES = [
        'DayNightCycle::dayDuration' => 90.5,
        'Season::yearDuration' => 400.5,
        'SignalSpin::axis' => ['x' => 0.0, 'y' => 0.0, 'z' => -1.0],
        'WaterDisturber::kind' => 'ripple',
        'FoliageInstances::instances' => [[1.5, 0.25, -2.0, 0.5, 1.25, 2, 0.75]],
        'PosePlayer::bindings' => ['hip' => 3, 'knee' => 4],
        'ProceduralMesh::nodes' => [['id' => 'box', 'type' => 'box', 'params' => ['width' => 2.5]]],
        'ProgressBoard::lines' => [['key' => 'board.line', 'params' => ['n' => 3], 'text' => 'Three']],
        'SkinnedMeshRenderer::parts' => [['mesh' => 'arm', 'material' => 'skin', 'castShadows' => false]],
        'StagedMover::waypoints' => [[0.25, 1.5, 0.0, -1.0], [0.75, 2.5, 1.0, -2.0]],
        'TerrainScatter::sets' => [['meshId' => 'rock', 'materialId' => 'stone', 'matrices' => 'AAAA']],
        'TransportRun::manual' => [2.0, 1.5, 1.25, 3.0, 0.5],
        'TransportRun::machine' => [6.0, 0.5, 0.25, 4.5, 1.5],
    ];

    private static int $sequence = 0;

    private string $projectDir = '';

    protected function tearDown(): void
    {
        if ($this->projectDir !== '') {
            array_map(unlink(...), glob($this->projectDir.'/scenes/*') ?: []);
            @rmdir($this->projectDir.'/scenes');
            @rmdir($this->projectDir);
        }
    }

    /** @return iterable<string, array{class-string}> */
    public static function components(): iterable
    {
        $engine = dirname((string) (new ReflectionClass(Transform3D::class))->getFileName(), 2);
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($engine, \FilesystemIterator::SKIP_DOTS));
        $classes = [];
        foreach ($files as $file) {
            $path = $file->getPathname();
            if (! str_ends_with($path, '.php') || ! str_contains((string) file_get_contents($path), '#[Serializable]')) {
                continue;
            }
            $class = 'PHPolygon\\'.str_replace(['/', '\\'], '\\', substr($path, strlen($engine) + 1, -4));
            if (class_exists($class) && is_subclass_of($class, ComponentInterface::class)
                && (new ReflectionClass($class))->getAttributes(Serializable::class) !== []
            ) {
                $classes[] = $class;
            }
        }
        sort($classes);
        foreach ($classes as $class) {
            yield substr((string) strrchr($class, '\\'), 1) => [$class];
        }
    }

    /** @param class-string $class */
    #[DataProvider('components')]
    public function test_a_prefab_class_keeps_every_value(string $class): void
    {
        foreach ([$this->defaults($class), $this->nonDefaults($class)] as $data) {
            $name = 'RoundTripPrefab'.(++self::$sequence);
            $source = (new PrefabClassGenerator)->generate(
                // On a child: the root's Transform3D is the instance's placement.
                ['name' => 'Thing', 'components' => [], 'children' => [['name' => 'Part', 'components' => [$data]]]],
                'PHPolygon\\Editor\\Tests\\Generated',
                $name,
            );
            $file = sys_get_temp_dir().'/'.$name.'_'.getmypid().'.php';
            file_put_contents($file, $source);
            set_error_handler(static function (int $severity, string $message) use ($source): never {
                throw new \ErrorException($message."\n".$source, 0, $severity);
            });
            try {
                require $file;
                $fqcn = 'PHPolygon\\Editor\\Tests\\Generated\\'.$name;
                $builder = new SceneBuilder;
                $builder->prefabInstance(new $fqcn, 'Thing');
                $built = null;
                foreach ($builder->getDeclarations()[0]->getChildren()[0]->getComponents() as $component) {
                    if ($component instanceof $class) {
                        $built = (new AttributeSerializer)->toArray($component);
                    }
                }
            } finally {
                restore_error_handler();
                unlink($file);
            }

            $this->assertEquals($data, json_decode((string) json_encode($built), true), $source);
        }
    }

    /** @param class-string $class */
    #[DataProvider('components')]
    public function test_the_scene_check_accepts_what_the_engine_writes_correctly(string $class): void
    {
        $data = ['name' => 'check', 'entities' => [
            ['name' => 'Default', 'components' => [$this->defaults($class)]],
            ['name' => 'Changed', 'components' => [$this->nonDefaults($class)]],
        ]];
        $transpiler = new SceneTranspiler;

        $result = SceneRoundTripCheck::check($data, $transpiler->fromArray($data), $transpiler);

        if ($result['lost'] !== []) {
            $this->assertContains($class, self::BROKEN_IN_SOME_ENGINES, implode('; ', $result['lost']));

            return;
        }
        $this->assertSame([], $result['changed']);
    }

    /** @return iterable<string, array{class-string}> */
    public static function fragileComponents(): iterable
    {
        foreach (self::BROKEN_IN_SOME_ENGINES as $class) {
            yield substr((string) strrchr($class, '\\'), 1) => [$class];
        }
    }

    /** @param class-string $class */
    #[DataProvider('fragileComponents')]
    public function test_saving_keeps_the_values_or_leaves_the_file_alone(string $class): void
    {
        $data = ['name' => 'fragile', 'entities' => [['name' => 'Thing', 'components' => [$this->nonDefaults($class)]]]];
        $context = $this->context($data);
        $path = $this->projectDir.'/scenes/Fragile.php';
        file_put_contents($path, "<?php // the previous scene\n");

        try {
            (new SaveSceneCommand)->execute($context);
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Not saved', $e->getMessage());
            $this->assertSame("<?php // the previous scene\n", file_get_contents($path));

            return;
        }

        $transpiler = new SceneTranspiler;
        $this->assertSame(
            ['lost' => [], 'changed' => []],
            SceneRoundTripCheck::check($data, (string) file_get_contents($path), $transpiler),
        );
    }

    public function test_a_tagged_persistent_child_is_saved_or_refused_never_dropped(): void
    {
        $context = $this->context(['name' => 'flags', 'entities' => [[
            'name' => 'Root',
            'components' => [],
            'children' => [['name' => 'Leaf', 'persistent' => true, 'tags' => ['a'], 'components' => []]],
        ]]]);

        try {
            $saved = (new SaveSceneCommand)->execute($context);
        } catch (RuntimeException $e) {
            // Engine 0.178.0 writes neither for a child.
            $this->assertStringContainsString('Leaf · tags', $e->getMessage());
            $this->assertFileDoesNotExist($this->projectDir.'/scenes/Flags.php');

            return;
        }

        $code = (string) file_get_contents($saved['saved']);
        $this->assertStringContainsString("->tag('a')", $code);
        $this->assertStringContainsString('->persist()', $code);
    }

    public function test_the_check_reports_a_value_the_file_does_not_carry(): void
    {
        $data = ['name' => 'check', 'entities' => [
            ['name' => 'Thing', 'components' => [['_class' => Transform3D::class, 'position' => ['x' => 1.0, 'y' => 2.0, 'z' => 3.0]]]],
        ]];
        $transpiler = new SceneTranspiler;
        $without = str_replace('position: new Vec3(1.0, 2.0, 3.0)', '', $transpiler->fromArray($data));

        $result = SceneRoundTripCheck::check($data, $without, $transpiler);

        $this->assertSame(['Thing · Transform3D (position)'], $result['lost']);
    }

    public function test_a_prefab_instance_without_a_position_can_be_saved(): void
    {
        $context = $this->context(['name' => 'placed', 'entities' => [
            ['name' => 'Lamp', 'prefab' => 'Nope\\Lamp', 'components' => [['_class' => Transform3D::class]]],
        ]]);

        $saved = (new SaveSceneCommand)->execute($context);

        $this->assertStringContainsString('use PHPolygon\\Math\\Vec3;', (string) file_get_contents($saved['saved']));
    }

    /** @param array<string, mixed> $data */
    private function context(array $data): EditorContext
    {
        $this->projectDir = sys_get_temp_dir().'/phpolygon-editor-roundtrip-'.uniqid();
        mkdir($this->projectDir.'/scenes', 0o755, true);

        $context = new EditorContext(
            manifest: new ProjectManifest(
                name: 'Test',
                version: '0.1.0',
                engineVersion: '*',
                scenesPath: 'scenes',
                assetsPath: 'assets',
                psr4Roots: [],
                entryScene: '',
            ),
            components: new ComponentRegistry,
            systems: new SystemRegistry,
            transpiler: new SceneTranspiler,
            projectDir: $this->projectDir,
        );
        $context->setActiveDocument(new SceneDocument($data));

        return $context;
    }

    /**
     * @param  class-string  $class
     * @return array<string, mixed>
     */
    private function defaults(string $class): array
    {
        return (array) json_decode((string) json_encode((new AttributeSerializer)->toArray(new $class)), true);
    }

    /**
     * Every serialized property with a value that is not its default, as the
     * document holds it.
     *
     * @param  class-string  $class
     * @return array<string, mixed>
     */
    private function nonDefaults(string $class): array
    {
        $data = $this->defaults($class);
        $short = substr((string) strrchr($class, '\\'), 1);
        foreach ((new ReflectionClass($class))->getProperties() as $property) {
            if ($property->getAttributes(Property::class) === []) {
                continue;
            }
            $name = $property->getName();
            $value = self::VALUES["{$short}::{$name}"] ?? $this->nonDefault($property, $data[$name] ?? null);
            $this->assertNotEquals($data[$name] ?? null, $value, "{$short}::{$name}: the test value is the default");
            $data[$name] = $value;
        }

        return (array) json_decode((string) json_encode($data), true);
    }

    private function nonDefault(ReflectionProperty $property, mixed $default): mixed
    {
        $type = $property->getType();
        $this->assertInstanceOf(\ReflectionNamedType::class, $type);
        $typeName = $type->getName();

        if (enum_exists($typeName)) {
            foreach ($typeName::cases() as $case) {
                $value = $case instanceof \BackedEnum ? $case->value : $case->name;
                if ($value !== $default) {
                    return $value;
                }
            }
        }

        preg_match('/@var\s+(list<\w+>|array<\w+,\s*\w+>)/', (string) $property->getDocComment(), $element);

        return match ($typeName) {
            'bool' => $default !== true,
            'int' => $default === 7 ? 8 : 7,
            'float' => 0.30000000000000004,
            'string' => 'value_'.$property->getName(),
            'array' => match ($element[1] ?? '') {
                'list<float>' => [1.5, -2.25, 3.0, 4.5, 5.25, 6.75],
                'list<int>' => [3, 4],
                'list<string>' => ['alpha', "it's beta"],
                'array<string, bool>' => ['door' => true, 'lamp' => false],
                'array<string, float>' => ['speed' => 1.5, 'load' => 3.25],
                default => $this->fail("{$property->class}::{$property->getName()} needs a value in VALUES"),
            },
            Vec2::class => (new Vec2(1.5, -2.5))->toArray(),
            Vec3::class => (new Vec3(1.5, -2.5, 3.5))->toArray(),
            Vec4::class => (new Vec4(1.5, -2.5, 3.5, 0.5))->toArray(),
            Quaternion::class => (new Quaternion(0.5, -0.5, 0.5, -0.5))->toArray(),
            Color::class => (new Color(0.125, 0.25, 0.375, 0.5))->toArray(),
            Rect::class => (new Rect(1.5, 2.5, 3.5, 4.5))->toArray(),
            default => $this->fail("{$property->class}::{$property->getName()}: no test value for {$typeName}"),
        };
    }
}
