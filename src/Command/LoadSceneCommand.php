<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Command;

use PHPolygon\Editor\Command\Meta\Arg;
use PHPolygon\Editor\Command\Meta\CommandInfo;
use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Project\ProjectAssetCache;
use PHPolygon\Editor\Project\ProjectCode;
use PHPolygon\Editor\Scene\DeclarativeSceneFile;
use PHPolygon\Editor\Scene\LargeScene;
use PHPolygon\Editor\Scene\SceneClassResolver;
use PHPolygon\Editor\Scene\SceneOrigin;
use PHPolygon\Editor\Scene\SceneReader;
use PHPolygon\Editor\Scene\SceneTwin;
use PHPolygon\Editor\SceneDocument;
use PHPolygon\Editor\Support\HeadlessEngine;
use PHPolygon\Editor\Support\Path;
use PHPolygon\Editor\Support\PhpCommand;
use PHPolygon\Scene\Scene;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Process\Process;

#[CommandInfo('scene', 'Load a scene and make it the active document.')]
#[Arg('sceneName', 'string', description: 'Scene name (see list_scenes)', oneOf: 'scene')]
#[Arg('scene', 'string', description: 'Alias of sceneName', oneOf: 'scene')]
class LoadSceneCommand implements CommandInterface
{
    private ?string $liveWorldWarning = null;

    /** @param array<string, mixed> $args */
    public function __construct(private readonly array $args = []) {}

    public function execute(EditorContext $context): array
    {
        $sceneName = (string) ($this->args['sceneName'] ?? $this->args['scene'] ?? '');
        if ($sceneName === '') {
            throw new RuntimeException("Missing 'sceneName' argument");
        }

        // Scenes are addressed by file basename. Accept a fully-qualified class
        // name too (e.g. a manifest entryScene like "CodeRescue\Scene\MainMenu")
        // by reducing it to the basename, so it is not mistaken for a path
        // under the scenes directory.
        if (str_contains($sceneName, '\\')) {
            $sceneName = substr((string) strrchr($sceneName, '\\'), 1);
        }

        $scenesDir = $context->getScenesDir();
        $jsonFile = Path::join($scenesDir, $sceneName.'.scene.json');

        // For the scene backed by the running game's World (its PHP build() is
        // empty by design), regenerate a fresh snapshot by running the project's
        // headless exporter — so the editor shows the game's real entities without
        // the game running. Best-effort: on failure we fall back to any existing
        // snapshot, then to the (empty) PHP scene.
        if ($sceneName === $context->manifest->liveWorldScene
            && $context->manifest->liveWorldCommand !== ''
        ) {
            $this->liveWorldWarning = $this->regenerateLiveWorld($context->manifest->liveWorldCommand, $jsonFile, $context->projectDir);
        }

        // Prefer an exported JSON snapshot (`<name>.scene.json`) — it is already
        // the transpiled format, so it loads directly without instantiating a
        // PHP scene class. This is how a live game world reaches the editor.
        if (is_file($jsonFile)) {
            return $this->loadJson($jsonFile, $sceneName, $context);
        }

        $sceneFile = Path::join($scenesDir, $sceneName.'.php');

        if (! file_exists($sceneFile)) {
            throw new RuntimeException("Scene file not found: {$sceneFile}");
        }

        // Load the scene class declared in the file.
        ProjectCode::load($sceneFile, $context->projectDir);

        $className = SceneClassResolver::classFor($sceneFile, $context);

        if (! class_exists($className)) {
            throw new RuntimeException("Scene class not found: {$className}");
        }

        // Guard against non-scene classes that live in the scenes folder
        // (abstract bases, traits, static helpers). Instantiating those —
        // e.g. a class with a private constructor — would be a fatal error.
        if (! is_subclass_of($className, Scene::class)) {
            throw new RuntimeException("Class {$className} is not a PHPolygon scene");
        }

        if (! (new ReflectionClass($className))->isInstantiable()) {
            throw new RuntimeException(
                "Scene {$className} cannot be instantiated (its constructor is not public)",
            );
        }

        // The scene's build() runs here, in-process. Game build()s routinely use
        // engine facades (Locale for prompts/labels, Textures for baked assets),
        // so a headless engine must be booted first or the facade throws
        // "Facade engine not set". Cheap + side-effect-free (see HeadlessEngine).
        // Game code names its files relative to the project root (assets it
        // reads, caches it writes), as when the game runs.
        $previous = (string) getcwd();
        chdir($context->projectDir);
        try {
            HeadlessEngine::ensure();

            $scene = new $className;
            ['data' => $data, 'skipped' => $skipped] = SceneReader::read($scene);

            // build() just populated the mesh/material registries; snapshot them so
            // subsequent get_mesh / get_material requests (fresh, empty registries)
            // can still serve assets the scene created imperatively.
            ProjectAssetCache::capture($context->projectDir);
        } finally {
            chdir($previous);
        }

        return $this->activate($context, $data, new SceneOrigin(
            $sceneFile,
            SceneOrigin::PHP,
            md5_file($sceneFile) ?: null,
            SceneOrigin::contentHash($data),
            DeclarativeSceneFile::handWritten((string) file_get_contents($sceneFile)),
            $skipped,
        ));
    }

    /**
     * Make the loaded data the active document and describe it to the caller.
     *
     * The document keeps the flat, on-disk component shape; the frontend gets
     * the nested shape it consumes for rendering and inspecting.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function activate(EditorContext $context, array $data, SceneOrigin $origin): array
    {
        $document = new SceneDocument($data);
        $document->setOrigin($origin);
        $context->setActiveDocument($document);

        $data = LargeScene::entities($data, is_array($data['entities'] ?? null) ? $data['entities'] : []);
        $data['readOnly'] = $origin->saveRefusal();
        $data['skippedComponents'] = $origin->skippedByClass();
        if ($this->liveWorldWarning !== null) {
            $data['warning'] = $this->liveWorldWarning;
        }

        return $data;
    }

    /**
     * Run the project's headless world-exporter to (re)write the live-world
     * snapshot at $outPath. A missing PHP binary, a broken exporter or a
     * timeout must not break scene loading: the caller then falls back to a
     * stale snapshot or the empty PHP scene, and returns the reason.
     */
    private function regenerateLiveWorld(string $command, string $outPath, string $projectDir): ?string
    {
        try {
            $process = Process::fromShellCommandline(
                PhpCommand::resolve($command).' '.escapeshellarg($outPath),
                $projectDir !== '' ? $projectDir : null,
                null,
                null,
                60.0,
            );
            $process->run();
            $error = $process->isSuccessful()
                ? null
                : (mb_strcut(trim($process->getErrorOutput()."\n".$process->getOutput()), 0, 600) ?: 'exit code '.$process->getExitCode());
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }

        return $error === null ? null : "The live world export failed, so this may be outdated: {$error}";
    }

    /**
     * Load a scene from an exported `*.scene.json` snapshot.
     *
     * @return array<string, mixed>
     */
    private function loadJson(string $path, string $sceneName, EditorContext $context): array
    {
        $raw = file_get_contents($path);
        $data = $raw !== false ? json_decode($raw, true) : null;
        if (! is_array($data)) {
            throw new RuntimeException("Invalid scene JSON: {$path}");
        }

        // Fall back to the filename if the snapshot omits its name.
        if (! isset($data['name']) || ! is_string($data['name'])) {
            $data['name'] = $sceneName;
        }

        $live = $sceneName === $context->manifest->liveWorldScene && $context->manifest->liveWorldCommand !== '';

        $twin = SceneTwin::path($path, $data);
        $readOnly = match (true) {
            $live => 'it is exported from the running game and overwritten on the next load',
            $twin !== null => SceneTwin::refusal($twin, $data, $context),
            default => null,
        };

        return $this->activate($context, $data, new SceneOrigin(
            $path,
            SceneOrigin::JSON,
            md5((string) $raw),
            SceneOrigin::contentHash($data),
            $readOnly,
        ));
    }
}
