<?php

declare(strict_types=1);

namespace App\Mcp\Window;

/** A window is running but did not complete the request. */
final class WindowUnreachable extends \RuntimeException
{
    public function __construct(
        string $message,
        /** True when the request was sent: the window may or may not have carried it out. */
        public readonly bool $sent,
    ) {
        parent::__construct($message);
    }
}
