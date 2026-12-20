<?php

declare(strict_types=1);

namespace App\Mcp\Window;

use Laravel\Mcp\Response;
use PHPolygon\Editor\Command\EditorCommandBus;
use PHPolygon\Editor\EditorContext;

/**
 * Decides, call by call, whether a tool runs in the running editor window or in
 * this process. The two have separate documents, so a change between them is
 * never silent: the call that notices it is not executed.
 */
final class WindowRouter
{
    public const WINDOW = 'window';

    public const STANDALONE = 'standalone';

    private ?string $mode = null;

    private int $window = 0;

    public function __construct(private readonly WindowGateway $gateway) {}

    /**
     * @param  array<string, mixed>  $arguments
     * @param  \Closure(): Response  $local  the tool in this process
     * @param  bool  $mutates  whether a mode change must stop the call
     */
    public function run(string $tool, array $arguments, bool $mutates, \Closure $local): Response
    {
        try {
            $connection = $this->gateway->connect();
        } catch (WindowUnreachable $e) {
            return Response::error($e->getMessage().' Nothing was executed.');
        }

        $mode = $connection === null ? self::STANDALONE : self::WINDOW;
        $notice = $this->transition($mode, $connection?->id() ?? 0);
        if ($notice !== null && $mutates) {
            $connection?->close();

            return Response::error($notice.' This call was NOT executed; check editor_status and repeat it if it still applies.');
        }

        if ($connection === null) {
            return $local();
        }

        try {
            $reply = $connection->call($tool, $arguments);
        } catch (WindowUnreachable $e) {
            return Response::error($e->sent
                ? $e->getMessage().' Whether the call was carried out is unknown: check with editor_status before repeating it.'
                : $e->getMessage().' Nothing was executed.');
        }

        return $reply['isError'] ? Response::error($reply['text']) : Response::text($reply['text']);
    }

    /** Records where calls go now and describes a change that matters. */
    private function transition(string $mode, int $window): ?string
    {
        [$before, $previous] = [$this->mode, $this->window];
        $this->mode = $mode;
        $this->window = $window;

        if ($before === self::WINDOW && $mode === self::STANDALONE) {
            $this->forgetLocalSession();

            return 'The editor window is no longer running. This MCP server now works on its own, with no project open: '
                .'call editor_open_project again. Whatever the window had not saved went with it.';
        }
        if ($before === self::WINDOW && $previous !== $window) {
            return 'The editor window was restarted, so its open documents may have changed.';
        }
        if ($before === self::STANDALONE && $mode === self::WINDOW && session('editor_project_dir')) {
            $scene = app(EditorContext::class)->getActiveDocument();
            $unsaved = $scene?->isDirty()
                ? " The unsaved changes in the scene \"{$scene->getName()}\" made here are not in the window."
                : '';

            return 'An editor window is running now; calls go to it and use its project and documents.'.$unsaved;
        }

        return null;
    }

    /** A stale standalone document must not be saved over what the window wrote. */
    private function forgetLocalSession(): void
    {
        session()->forget(['editor_project_dir', 'editor_active_document', 'editor_active_ui', 'editor_active_panel_layout']);
        app()->forgetInstance(EditorContext::class);
        app()->forgetInstance(EditorCommandBus::class);
    }
}
