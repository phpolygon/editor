<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Tests\Project;

use PHPolygon\Editor\Project\ProjectCode;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ProjectCodeTest extends TestCase
{
    public function test_declared_names_are_the_unconditional_declarations(): void
    {
        $source = <<<'PHP'
            <?php
            namespace Some\Space;
            use function Other\helper;
            final class One { public function method(): string { return Two::class; } }
            interface Two {}
            trait Three {}
            enum Four {}
            function &five() { return $x; }
            $closure = function () {};
            $anonymous = new class {};
            if (! function_exists('Some\Space\six')) { function six() {} }
            PHP;

        $this->assertSame(
            ['Some\\Space\\One', 'Some\\Space\\Two', 'Some\\Space\\Three', 'Some\\Space\\Four', 'Some\\Space\\five'],
            ProjectCode::declaredNames($source),
        );
        $this->assertSame(['A\\B', 'C'], ProjectCode::declaredNames('<?php namespace A { class B {} } namespace { class C {} }'));
    }

    public function test_a_second_file_with_a_taken_name_is_an_exception_not_a_fatal(): void
    {
        $token = 'Clash'.bin2hex(random_bytes(5));
        $files = [];
        foreach (['one', 'two'] as $name) {
            $files[] = $file = sys_get_temp_dir()."/$token-$name.php";
            file_put_contents($file, "<?php class $token {}");
        }

        try {
            ProjectCode::load($files[0], sys_get_temp_dir());
            ProjectCode::load($files[0], sys_get_temp_dir());

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage("$token is already declared");
            ProjectCode::load($files[1], sys_get_temp_dir());
        } finally {
            array_map('unlink', $files);
        }
    }
}
