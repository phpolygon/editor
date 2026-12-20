<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Project;

use PHPolygon\Editor\EditorContext;

/** Runs a command in a fresh process when this one holds outdated project code. */
interface CommandIsolation
{
    public function required(string $command, EditorContext $context): bool;

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed> the command's result; the context's documents are updated
     */
    public function dispatch(string $command, array $args, EditorContext $context): array;
}
