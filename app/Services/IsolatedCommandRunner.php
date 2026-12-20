<?php

namespace App\Services;

use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Project\CommandIsolation;
use PHPolygon\Editor\Project\ProjectCode;
use PHPolygon\Editor\Scene\PrefabBaseline;
use PHPolygon\Editor\SceneDocument;
use PHPolygon\Editor\UI\WidgetDocument;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\UI\PanelLayout;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Runs editor commands through `artisan editor:isolated`: a new PHP process that
 * loads the open project's code as it is on disk now. The active documents go
 * there and come back.
 */
final class IsolatedCommandRunner implements CommandIsolation
{
    /** Commands that run scene classes. */
    private const RUNS_SCENES = ['load_scene', 'list_scenes'];

    public function required(string $command, EditorContext $context): bool
    {
        return match ($this->staleness($context)) {
            ProjectCode::CURRENT => false,
            ProjectCode::SCENES_STALE => in_array($command, self::RUNS_SCENES, true),
            default => true,
        };
    }

    public function staleness(EditorContext $context): int
    {
        return $context->projectDir === ''
            ? ProjectCode::CURRENT
            : ProjectCode::staleness($context->projectDir, $context->manifest->psr4Roots, $context->getScenesDir());
    }

    public function dispatch(string $command, array $args, EditorContext $context): array
    {
        $scene = $context->getActiveDocument();
        $reply = $this->run($context->projectDir, [
            'command' => $command,
            'args' => $args,
            'scene' => $scene === null ? null : ['state' => $scene->toState(), 'dirty' => $scene->isDirty()],
            'ui' => $context->getActiveWidgetDocument()?->toArray(),
            'panel' => $context->getActivePanelLayout()?->toArray(),
        ]);

        // What the other process built or wrote supersedes what is cached here.
        MeshRegistry::clear();
        MaterialRegistry::clear();
        PrefabBaseline::forget();

        $this->apply($context, $reply);

        if (isset($reply['error'])) {
            throw new RuntimeException((string) $reply['error']);
        }

        return $reply['result'];
    }

    /**
     * The component schemas of a project whose classes this process cannot load.
     *
     * @return array<string, mixed>
     */
    public function components(string $projectDir): array
    {
        $reply = $this->run($projectDir, ['command' => null]);
        if (isset($reply['error'])) {
            throw new RuntimeException((string) $reply['error']);
        }

        return $reply['result'];
    }

    /**
     * Documents the command left alone stay the very same objects.
     *
     * @param  array<string, mixed>  $reply
     */
    private function apply(EditorContext $context, array $reply): void
    {
        if (is_array($scene = $reply['scene'] ?? null)) {
            $document = SceneDocument::fromState($scene['state']);
            $current = $context->getActiveDocument();
            if (! $scene['replaced'] && $current !== null) {
                $current->adopt($document);
                $document = $current;
            }
            $document->setDirty($scene['dirty']);
            $context->setActiveDocument($document);
        }

        if (is_array($ui = $reply['ui'] ?? null) && $ui !== $context->getActiveWidgetDocument()?->toArray()) {
            $context->setActiveWidgetDocument(new WidgetDocument($ui['name'], $ui['root']));
        }

        if (is_array($panel = $reply['panel'] ?? null) && $panel != $context->getActivePanelLayout()?->toArray()) {
            $context->setActivePanelLayout(PanelLayout::fromArray($panel));
        }
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    private function run(string $projectDir, array $request): array
    {
        $in = (string) tempnam(sys_get_temp_dir(), 'edi');
        $out = (string) tempnam(sys_get_temp_dir(), 'edo');

        try {
            file_put_contents($in, json_encode(
                ['projectDir' => $projectDir] + $request,
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
            ));

            $ini = php_ini_loaded_file();
            $process = new Process(
                [PHP_BINARY, ...($ini === false ? [] : ['-c', $ini]), base_path('artisan'), 'editor:isolated', $in, $out],
                base_path(),
                null,
                null,
                300.0,
            );
            $process->run();

            $reply = json_decode((string) file_get_contents($out), true);
            if (! is_array($reply)) {
                $output = trim($process->getErrorOutput()."\n".$process->getOutput());
                throw new RuntimeException('The project code failed to run: '.mb_substr($output, 0, 2000));
            }

            return $reply;
        } finally {
            @unlink($in);
            @unlink($out);
        }
    }
}
