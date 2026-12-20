<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Command\Meta;

use Attribute;

/**
 * Self-description of an editor command: the discovery group and a one-line
 * summary. Its arguments are declared with repeated {@see Arg} attributes on the
 * same class.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class CommandInfo
{
    public function __construct(
        public string $group,
        public string $description,
    ) {}
}
