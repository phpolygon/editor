<?php

declare(strict_types=1);

namespace App\Mcp\Window;

interface WindowConnection
{
    /** Identifies the window process, so a restarted window is told apart. */
    public function id(): int;

    /**
     * Run one MCP tool inside the window.
     *
     * @param  array<string, mixed>  $arguments
     * @return array{text: string, isError: bool}
     *
     * @throws WindowUnreachable
     */
    public function call(string $tool, array $arguments): array;

    public function close(): void;
}
