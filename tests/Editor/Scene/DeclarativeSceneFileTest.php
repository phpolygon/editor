<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Tests\Scene;

use PHPolygon\ECS\SystemPhase;
use PHPolygon\Editor\Scene\DeclarativeSceneFile;
use PHPolygon\Scene\Transpiler\SceneTranspiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DeclarativeSceneFileTest extends TestCase
{
    public function test_what_the_generator_writes_is_editable(): void
    {
        $source = (new SceneTranspiler)->fromArray([
            '_version' => 1,
            '_scene' => 'App\\Scene\\Level',
            'name' => 'level',
            'systems' => ['PHPolygon\\System\\Renderer3DSystem'],
            'entities' => [[
                'name' => 'Root',
                'persistent' => true,
                'tags' => ['world'],
                'components' => [
                    ['_class' => 'PHPolygon\\Component\\Transform3D', 'position' => ['x' => -1.5, 'y' => 0, 'z' => 2]],
                    ['_class' => 'PHPolygon\\Component\\MeshRenderer', 'meshId' => 'box', 'materialId' => 'stone'],
                ],
                'children' => [['name' => 'Child', 'components' => []]],
            ]],
        ]);

        $this->assertNull(DeclarativeSceneFile::handWritten($source), $source);
    }

    public function test_closures_and_enum_cases_of_the_generator_are_editable(): void
    {
        $source = "<?php\nnamespace App\\Scene;\nuse PHPolygon\\Scene\\Scene;\nuse PHPolygon\\ECS\\SystemPhase;\n"
            ."use PHPolygon\\Component\\Transform3D;\nclass Level extends Scene {\n    public function build(\$builder): void {\n"
            ."        \$builder->entity('A')->with((static function (): Transform3D {\n            \$c = new Transform3D();\n"
            ."            \$c->position = SystemPhase::".SystemPhase::cases()[0]->name.";\n            return \$c;\n        })());\n    }\n}\n";

        $this->assertNull(DeclarativeSceneFile::handWritten($source), $source);
    }

    /** @return iterable<string, array{string}> */
    public static function handWritten(): iterable
    {
        yield 'comment' => ['// keep me
            $builder->entity(\'A\');'];
        yield 'loop' => ['for ($i = 0; $i < 2; $i++) { $builder->entity(\'A\'); }'];
        yield 'variable' => ['$name = \'A\'; $builder->entity($name);'];
        yield 'helper call' => ['$this->lamps($builder);'];
        yield 'static helper' => ['Lamps::place($builder);'];
        yield 'function' => ['$builder->entity(sprintf(\'A\'));'];
        yield 'class constant' => ['$builder->entity(self::NAME);'];
        yield 'global constant' => ['$builder->entity(PHP_EOL);'];
        yield 'arithmetic' => ['$builder->entity(\'A\')->rotated(2 - 1);'];
    }

    #[DataProvider('handWritten')]
    public function test_code_a_save_would_replace_is_read_only(string $body): void
    {
        $source = "<?php\nnamespace App\\Scene;\nuse PHPolygon\\Scene\\Scene;\nclass Level extends Scene {\n"
            ."    public function build(\$builder): void { {$body} }\n}\n";

        $this->assertNotNull(DeclarativeSceneFile::handWritten($source));
    }
}
