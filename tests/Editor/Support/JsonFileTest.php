<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Tests\Support;

use PHPolygon\Editor\Support\JsonFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class JsonFileTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function styles(): iterable
    {
        yield 'one line' => ['{"a":1.0,"b":{},"c":[],"d":"é/x"}'];
        yield 'one line with newline' => ["{\"a\":\"\\u00e9\"}\n"];
        yield 'two spaces, CRLF' => ["{\r\n  \"a\": [\r\n    1\r\n  ]\r\n}"];
        yield 'four spaces' => ["{\n    \"a\": {}\n}\n"];
    }

    #[DataProvider('styles')]
    public function test_unchanged_data_is_written_byte_for_byte(string $original): void
    {
        $this->assertSame($original, JsonFile::encode(json_decode($original, true), $original));
    }
}
