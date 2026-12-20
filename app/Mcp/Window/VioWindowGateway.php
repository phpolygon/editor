<?php

declare(strict_types=1);

namespace App\Mcp\Window;

use PHPolygon\NativePhpVio\Bridge\BridgeClient;
use PHPolygon\NativePhpVio\Bridge\BridgeException;

/**
 * Reaches a window run by the php-vio driver (`php artisan native:vio`). Without
 * the driver package installed there is no such window.
 */
final class VioWindowGateway implements WindowGateway
{
    public function __construct(private readonly string $appPath, private readonly bool $enabled) {}

    public function connect(): ?WindowConnection
    {
        if (! $this->enabled || ! class_exists(BridgeClient::class)) {
            return null;
        }

        try {
            $client = BridgeClient::connect($this->appPath);
        } catch (BridgeException $e) {
            throw new WindowUnreachable($e->getMessage(), $e->sent);
        }

        return $client === null ? null : new class($client) implements WindowConnection
        {
            public function __construct(private readonly BridgeClient $client) {}

            public function id(): int
            {
                return $this->client->pid;
            }

            public function call(string $tool, array $arguments): array
            {
                try {
                    $reply = $this->client->request(['tool' => $tool, 'arguments' => (object) $arguments], 300.0);
                } catch (BridgeException $e) {
                    throw new WindowUnreachable($e->getMessage(), $e->sent);
                }
                $body = $reply['body'];
                if ($reply['status'] !== 200 || ! is_array($body) || ! is_string($body['text'] ?? null)) {
                    $detail = is_array($body) ? ($body['message'] ?? '') : (is_string($body) ? strtok($body, "\n") : '');
                    throw new WindowUnreachable("The window failed to run the request (HTTP {$reply['status']}). {$detail}", true);
                }

                return ['text' => $body['text'], 'isError' => (bool) ($body['isError'] ?? false)];
            }

            public function close(): void
            {
                $this->client->close();
            }
        };
    }
}
