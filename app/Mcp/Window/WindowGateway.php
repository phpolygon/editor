<?php

declare(strict_types=1);

namespace App\Mcp\Window;

/** The way from the MCP process into a running editor window. */
interface WindowGateway
{
    /**
     * The running window, or null when there is none.
     *
     * @throws WindowUnreachable
     */
    public function connect(): ?WindowConnection;
}
