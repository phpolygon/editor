<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Command\Meta;

use Attribute;

/**
 * One argument an editor command reads from its `$args` array.
 *
 * `type` is one of string, int, number, bool, array, object, mixed, or a union
 * such as `string|array`. Arguments sharing a `oneOf` label are alternatives of
 * which at least one must be given.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class Arg
{
    public function __construct(
        public string $name,
        public string $type,
        public bool $required = false,
        public mixed $default = null,
        public string $description = '',
        public ?string $oneOf = null,
    ) {}
}
