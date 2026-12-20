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
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * Runs editor commands through `artisan editor:isolated`: another PHP process
 * that loads the open project's code as it is on disk now. The active documents
 * go there and come back.
 *
 * That process stays for the following commands, until it reports that its own
 * code is outdated too and a new one takes its place.
 */
final class IsolatedCommandRunner implements CommandIsolation
{
    /** Commands that run scene classes. */
    private const RUNS_SCENES = ['load_scene', 'list_scenes'];

    /** The other process writes one of these lines after each request. */
    public const DONE = "\x1eeditor:done";

    public const OUTDATED = "\x1eeditor:outdated";

    private const TIMEOUT = 300.0;

    private ?Process $process = null;

    private ?InputStream $input = null;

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

            // A process that is outdated runs nothing, so asking a new one is safe.
            if ($this->send($in, $out) === self::OUTDATED) {
                $this->stop();
                $this->send($in, $out);
            }

            $reply = json_decode((string) file_get_contents($out), true);
            if (! is_array($reply)) {
                throw new RuntimeException('The project code failed to run: the process gave no answer.');
            }

            return $reply;
        } finally {
            @unlink($in);
            @unlink($out);
        }
    }

    /** @return self::DONE|self::OUTDATED */
    private function send(string $in, string $out): string
    {
        $process = $this->process();
        $this->input->write(json_encode([$in, $out], JSON_THROW_ON_ERROR)."\n");

        $output = '';
        $deadline = microtime(true) + self::TIMEOUT;
        while (true) {
            // Read the state first: what a process wrote before ending is still read.
            $running = $process->isRunning();
            $output .= $process->getIncrementalOutput();
            foreach ([self::DONE, self::OUTDATED] as $marker) {
                if (str_contains($output, $marker."\n")) {
                    return $marker;
                }
            }
            if (! $running || microtime(true) > $deadline) {
                $errors = trim($process->getErrorOutput()."\n".$output);
                $this->stop();
                throw new RuntimeException('The project code failed to run: '.mb_substr($errors, 0, 2000));
            }
            usleep(2000);
        }
    }

    private function process(): Process
    {
        if ($this->process?->isRunning()) {
            return $this->process;
        }

        $ini = php_ini_loaded_file();
        $this->input = new InputStream;
        $this->process = new Process(
            [PHP_BINARY, ...($ini === false ? [] : ['-c', $ini]), base_path('artisan'), 'editor:isolated'],
            base_path(),
            null,
            $this->input,
            null,
        );
        $this->process->start();

        return $this->process;
    }

    private function stop(): void
    {
        $this->input?->close();
        $this->process?->stop(1);
        $this->process = null;
        $this->input = null;
    }
}
