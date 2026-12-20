<?php

namespace App\Console\Commands;

use App\Services\IsolatedCommandRunner;
use Illuminate\Console\Command;
use PHPolygon\Editor\Command\EditorCommandBus;
use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Project\ProjectCode;
use PHPolygon\Editor\Registry\ComponentRegistry;
use PHPolygon\Editor\SceneDocument;
use PHPolygon\Editor\UI\WidgetDocument;
use PHPolygon\UI\PanelLayout;

/**
 * Runs editor commands for {@see IsolatedCommandRunner}, one request per line on
 * stdin until it closes. Request and reply travel through files, so that
 * whatever project code prints cannot corrupt them.
 */
class RunIsolatedCommand extends Command
{
    protected $signature = 'editor:isolated';

    protected $description = 'Run editor commands in a process of their own (internal)';

    protected $hidden = true;

    private ?string $projectDir = null;

    public function handle(IsolatedCommandRunner $runner): int
    {
        while (($line = fgets(STDIN)) !== false) {
            [$in, $out] = json_decode($line, true, 2, JSON_THROW_ON_ERROR);
            $request = json_decode((string) file_get_contents($in), true, 512, JSON_THROW_ON_ERROR);

            session()->flush();
            session(['editor_project_dir' => $request['projectDir']]);
            app()->forgetInstance(EditorContext::class);
            app()->forgetInstance(EditorCommandBus::class);
            $context = app(EditorContext::class);

            $outdated = $this->projectDir !== null && $this->projectDir !== $request['projectDir'];
            $this->projectDir = $request['projectDir'];
            $outdated = $outdated || ($request['command'] === null
                ? $runner->staleness($context) !== ProjectCode::CURRENT
                : $runner->required($request['command'], $context));
            if ($outdated) {
                echo IsolatedCommandRunner::OUTDATED."\n";

                return self::SUCCESS;
            }

            file_put_contents($out, json_encode(
                $this->answer($request, $context),
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE,
            ));
            echo "\n".IsolatedCommandRunner::DONE."\n";
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    private function answer(array $request, EditorContext $context): array
    {
        if ($request['command'] === null) {
            return ['result' => app(ComponentRegistry::class)->toArray()];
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

        return $reply + [
            'scene' => $scene === null ? null : [
                'state' => $scene->toState(),
                'dirty' => $scene->isDirty(),
                'replaced' => $scene !== $before,
            ],
            'ui' => $context->activeWidgetDocument?->toArray(),
            'panel' => $context->activePanelLayout?->toArray(),
        ];
    }
}
