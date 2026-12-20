<?php

namespace App\Console\Commands;

use App\Services\IsolatedCommandRunner;
use Illuminate\Console\Command;
use PHPolygon\Editor\Command\EditorCommandBus;
use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Registry\ComponentRegistry;
use PHPolygon\Editor\SceneDocument;
use PHPolygon\Editor\UI\WidgetDocument;
use PHPolygon\UI\PanelLayout;

/**
 * One editor command in a process of its own, spawned by
 * {@see IsolatedCommandRunner}. Request and reply travel through
 * files, so that whatever project code prints cannot corrupt them.
 */
class RunIsolatedCommand extends Command
{
    protected $signature = 'editor:isolated {request} {reply}';

    protected $description = 'Run one editor command in a fresh process (internal)';

    protected $hidden = true;

    public function handle(): int
    {
        $request = json_decode((string) file_get_contents($this->argument('request')), true, 512, JSON_THROW_ON_ERROR);

        session(['editor_project_dir' => $request['projectDir']]);
        $context = app(EditorContext::class);

        if ($request['command'] === null) {
            return $this->reply(['result' => app(ComponentRegistry::class)->toArray()]);
        }

        if ($request['scene'] !== null) {
            $scene = SceneDocument::fromState($request['scene']['state']);
            $scene->setDirty($request['scene']['dirty']);
            $context->activeDocument = $scene;
        }
        if ($request['ui'] !== null) {
            $context->activeWidgetDocument = new WidgetDocument($request['ui']['name'], $request['ui']['root']);
        }
        if ($request['panel'] !== null) {
            $context->activePanelLayout = PanelLayout::fromArray($request['panel']);
        }
        $before = $context->activeDocument;

        try {
            $reply = ['result' => app(EditorCommandBus::class)->dispatch($request['command'], $request['args'])];
        } catch (\Throwable $e) {
            $reply = ['error' => $e->getMessage()];
        }

        $scene = $context->activeDocument;

        return $this->reply($reply + [
            'scene' => $scene === null ? null : [
                'state' => $scene->toState(),
                'dirty' => $scene->isDirty(),
                'replaced' => $scene !== $before,
            ],
            'ui' => $context->activeWidgetDocument?->toArray(),
            'panel' => $context->activePanelLayout?->toArray(),
        ]);
    }

    /** @param array<string, mixed> $reply */
    private function reply(array $reply): int
    {
        file_put_contents($this->argument('reply'), json_encode(
            $reply,
            JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE,
        ));

        return self::SUCCESS;
    }
}
