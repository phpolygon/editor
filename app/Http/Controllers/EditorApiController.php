<?php

namespace App\Http\Controllers;

use App\Services\GameBuildRunner;
use App\Services\GameRunner;
use App\Services\ProjectCodeLoader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Native\Desktop\Dialog;
use PHPolygon\Editor\Command\EditorCommandBus;
use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Project\AssetImporter;
use PHPolygon\Editor\Project\ProjectImporter;
use PHPolygon\Editor\Project\ProjectLoader;
use PHPolygon\Editor\Project\RecentProjects;
use PHPolygon\Editor\Scene\EntityFormatter;
use PHPolygon\Editor\Support\AssetConflict;
use PHPolygon\Editor\Support\Path;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class EditorApiController extends Controller
{
    public function dispatch(Request $request, EditorCommandBus $bus): JsonResponse
    {
        $request->validate([
            'command' => 'required|string',
            'args' => 'array',
        ]);

        try {
            $result = $bus->dispatch(
                $request->input('command'),
                $request->input('args', []),
            );

            return response()->json(['ok' => true, 'data' => $result]);
        } catch (AssetConflict $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 409);
        } catch (\Throwable $e) {
            return response()->json([
                'ok' => false,
                'error' => $e->getMessage(),
            ], 422);
        }
    }

    public function project(EditorContext $context): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'data' => [
                'manifest' => $context->manifest->toArray(),
                'projectDir' => $context->projectDir,
                'opened' => $context->projectDir !== '',
            ],
        ]);
    }

    public function openProject(
        Request $request,
        ProjectLoader $loader,
        RecentProjects $recent,
    ): JsonResponse {
        $request->validate(['dir' => 'required|string']);

        $dir = $request->input('dir');

        if (! is_dir($dir)) {
            // Drop a stale entry if the user opened it from the recent menu.
            $recent->remove($dir);

            return response()->json(['ok' => false, 'error' => "Directory not found: {$dir}"], 422);
        }

        return $this->loadProject($dir, $loader, $recent);
    }

    /**
     * Recently opened projects, most-recent first. Stale entries (manifest
     * gone) are pruned before returning so the menu never offers dead paths.
     */
    public function recentProjects(RecentProjects $recent): JsonResponse
    {
        return response()->json(['ok' => true, 'data' => ['recent' => $recent->prune()]]);
    }

    /**
     * Built by the container so it gets the bound client of a desktop driver; Dialog::new() in released
     * nativephp/desktop creates its own Electron client.
     */
    private function dialog(): Dialog
    {
        return app(Dialog::class);
    }

    public function openProjectDialog(
        ProjectLoader $loader,
        RecentProjects $recent,
    ): JsonResponse {
        try {
            $dir = $this->dialog()
                ->title('Open PHPolygon Project')
                ->folders()
                ->button('Open')
                ->open();
        } catch (\Throwable $e) {
            // NativePHP's Dialog facade talks to the Electron bridge on
            // localhost:4000. Web-only runs (`composer dev`) have no
            // Electron — the frontend can fall back to prompting for a
            // path and POSTing to /project/open directly.
            return response()->json([
                'ok' => false,
                'error' => 'Native dialog unavailable',
                'fallback' => 'path-input',
            ], 503);
        }

        if (! $dir || ! is_dir($dir)) {
            return response()->json(['ok' => false, 'error' => 'No directory selected'], 422);
        }

        return $this->loadProject($dir, $loader, $recent);
    }

    public function importProject(
        Request $request,
        ProjectImporter $importer,
        ProjectLoader $loader,
        RecentProjects $recent,
    ): JsonResponse {
        $request->validate(['dir' => 'required|string']);

        return $this->importAndLoad($request->input('dir'), $importer, $loader, $recent);
    }

    public function importProjectDialog(
        ProjectImporter $importer,
        ProjectLoader $loader,
        RecentProjects $recent,
    ): JsonResponse {
        try {
            $dir = $this->dialog()
                ->title('Import PHPolygon Project')
                ->folders()
                ->button('Import')
                ->open();
        } catch (\Throwable $e) {
            // No Electron bridge (web-only `composer dev`): the frontend
            // falls back to prompting for a path and POSTing to /project/import.
            return response()->json([
                'ok' => false,
                'error' => 'Native dialog unavailable',
                'fallback' => 'path-input',
            ], 503);
        }

        if (! $dir || ! is_dir($dir)) {
            return response()->json(['ok' => false, 'error' => 'No directory selected'], 422);
        }

        return $this->importAndLoad($dir, $importer, $loader, $recent);
    }

    /**
     * Pick a folder via the native dialog and return its path (without opening
     * anything) — used by the "New Project" flow to choose where the project
     * directory gets created. Falls back to a path prompt when there is no
     * Electron bridge (web-only `composer dev`), mirroring openProjectDialog.
     */
    public function pickFolder(): JsonResponse
    {
        try {
            $dir = $this->dialog()
                ->title('Select folder for the new project')
                ->folders()
                ->button('Select')
                ->open();
        } catch (\Throwable $e) {
            return response()->json([
                'ok' => false,
                'error' => 'Native dialog unavailable',
                'fallback' => 'path-input',
            ], 503);
        }

        if (! $dir || ! is_dir($dir)) {
            return response()->json(['ok' => false, 'error' => 'No folder selected'], 422);
        }

        return response()->json(['ok' => true, 'data' => ['dir' => $dir]]);
    }

    /**
     * Start a detached package build for the currently open project and return
     * a build id the UI polls via buildStatus. Requires an open project whose
     * dependencies are installed (vendor/bin/phpolygon present).
     */
    public function buildStart(Request $request, EditorContext $context, GameBuildRunner $runner): JsonResponse
    {
        $projectDir = $context->projectDir;
        if ($projectDir === '' || ! is_dir($projectDir)) {
            return response()->json(['ok' => false, 'error' => 'No project is open'], 422);
        }
        if (! is_file(Path::join($projectDir, 'vendor/bin/phpolygon'))) {
            return response()->json([
                'ok' => false,
                'error' => 'Project dependencies are not installed yet. Install them first.',
            ], 422);
        }

        $platform = (string) $request->input('platform', '');
        $variant = $request->input('variant') === 'steam' ? 'steam' : 'base';
        $phpVersion = $request->input('phpVersion') === '8.4' ? '8.4' : '8.5';
        $docker = $request->boolean('docker');
        $platforms = (string) $request->input('platforms', '');

        $id = $runner->start($projectDir, $platform, $variant, $phpVersion, $docker, $platforms);

        return response()->json(['ok' => true, 'data' => [
            'buildId' => $id,
            'outputDir' => Path::join($projectDir, 'build'),
        ]]);
    }

    /** Poll the live log + completion state of a build started via buildStart. */
    public function buildStatus(Request $request, GameBuildRunner $runner): JsonResponse
    {
        return response()->json(['ok' => true, 'data' => $runner->status((string) $request->input('id', ''))]);
    }

    /**
     * Launch the open project for the Play button.
     *
     * The two failure modes worth catching up front are a project with no
     * dependencies installed (the entry point would die on a missing
     * `vendor/autoload.php`) and a missing entry point — both produce a
     * cryptic PHP error deep in a detached log otherwise.
     */
    public function playStart(EditorContext $context, GameRunner $runner): JsonResponse
    {
        $projectDir = $context->projectDir;
        if ($projectDir === '' || ! is_dir($projectDir)) {
            return response()->json(['ok' => false, 'error' => 'No project is open'], 422);
        }

        if (! is_file(Path::join($projectDir, 'vendor/autoload.php'))) {
            return response()->json([
                'ok' => false,
                'error' => 'Project dependencies are not installed yet. Install them first.',
            ], 422);
        }

        $command = $context->manifest->resolvedRunCommand();
        if ($context->manifest->runCommand === ''
            && ! is_file(Path::join($projectDir, 'game.php'))) {
            return response()->json([
                'ok' => false,
                'error' => 'No game.php in the project. Add one, or set "runCommand" in phpolygon.project.json.',
            ], 422);
        }

        return response()->json(['ok' => true, 'data' => [
            'playId' => $runner->start($projectDir, $command),
            'command' => $command,
        ]]);
    }

    public function playStatus(Request $request, GameRunner $runner): JsonResponse
    {
        return response()->json(['ok' => true, 'data' => $runner->status((string) $request->input('id', ''))]);
    }

    /**
     * The running game's live ECS world, for the editor's play-mode viewport.
     *
     * The game exports it itself (`Engine::enableEditorSync()`); this only reads
     * what is on disk. `since` lets the poll skip unchanged snapshots — the
     * engine only re-exports when the world structurally advances, so most
     * polls have nothing new to send.
     *
     * A game that does not enable sync returns `available: false`, which the UI
     * reports rather than leaving the viewport silently showing authored state.
     */
    public function playWorld(Request $request, GameRunner $runner): JsonResponse
    {
        $world = $runner->world((string) $request->input('id', ''));
        if ($world === null) {
            return response()->json(['ok' => true, 'data' => ['available' => false]]);
        }

        $since = (int) $request->input('since', 0);
        if ($since > 0 && $world['mtime'] <= $since) {
            return response()->json(['ok' => true, 'data' => [
                'available' => true,
                'changed' => false,
                'mtime' => $world['mtime'],
            ]]);
        }

        /** @var list<array<string, mixed>> $entities */
        $entities = is_array($world['data']['entities'] ?? null)
            ? array_values($world['data']['entities'])
            : [];

        return response()->json(['ok' => true, 'data' => [
            'available' => true,
            'changed' => true,
            'mtime' => $world['mtime'],
            'entities' => EntityFormatter::nestComponents($entities),
        ]]);
    }

    public function playStop(Request $request, GameRunner $runner): JsonResponse
    {
        $id = (string) $request->input('id', '');
        $runner->stop($id !== '' ? $id : $runner->currentId());

        return response()->json(['ok' => true, 'data' => ['stopping' => true]]);
    }

    public function browseAsset(EditorContext $context, AssetImporter $importer): JsonResponse
    {
        try {
            $assetsDir = $context->getAssetsDir();
            $path = $this->dialog()
                ->title('Select Asset')
                ->files()
                ->defaultPath($assetsDir)
                ->open();
        } catch (\Throwable $e) {
            return response()->json([
                'ok' => false,
                'error' => 'Native dialog unavailable',
                'fallback' => 'path-input',
            ], 503);
        }

        if (! $path) {
            return response()->json(['ok' => false, 'error' => 'No file selected'], 422);
        }

        try {
            $asset = $importer->reference($context->getAssetsDir(), $path);
        } catch (\RuntimeException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true, 'data' => $asset]);
    }

    public function assets(Request $request, EditorContext $context): JsonResponse
    {
        $subPath = $request->input('path', '');
        $assetsDir = $context->getAssetsDir();
        $fullPath = $subPath ? $assetsDir.DIRECTORY_SEPARATOR.$subPath : $assetsDir;

        if (! is_dir($fullPath)) {
            return response()->json(['ok' => true, 'data' => ['files' => [], 'path' => $subPath]]);
        }

        $files = [];
        $iterator = new \DirectoryIterator($fullPath);
        foreach ($iterator as $file) {
            if ($file->isDot()) {
                continue;
            }
            $files[] = [
                'name' => $file->getFilename(),
                'isDir' => $file->isDir(),
                'size' => $file->isFile() ? $file->getSize() : 0,
                'ext' => $file->isFile() ? $file->getExtension() : null,
            ];
        }

        usort($files, fn ($a, $b) => ($b['isDir'] <=> $a['isDir']) ?: strcmp($a['name'], $b['name']));

        return response()->json(['ok' => true, 'data' => ['files' => $files, 'path' => $subPath]]);
    }

    public function assetFile(Request $request, EditorContext $context): BinaryFileResponse|JsonResponse
    {
        $relPath = (string) $request->input('path', '');
        if ($relPath === '') {
            return response()->json(['ok' => false, 'error' => 'Missing path'], 422);
        }

        $assetsDir = realpath($context->getAssetsDir());
        if ($assetsDir === false) {
            return response()->json(['ok' => false, 'error' => 'Assets directory not found'], 404);
        }

        $candidate = realpath($assetsDir.DIRECTORY_SEPARATOR.$relPath);
        if ($candidate === false || ! is_file($candidate) || ! str_starts_with($candidate, $assetsDir.DIRECTORY_SEPARATOR)) {
            return response()->json(['ok' => false, 'error' => 'File not found'], 404);
        }

        return response()->file($candidate);
    }

    /**
     * Generate the editor manifest for a folder that lacks one (or load the
     * existing one), then open the project. The response carries a `created`
     * flag so the UI can distinguish a fresh import from opening a project
     * that was already initialized.
     */
    private function importAndLoad(
        string $dir,
        ProjectImporter $importer,
        ProjectLoader $loader,
        RecentProjects $recent,
    ): JsonResponse {
        if (! is_dir($dir)) {
            return response()->json(['ok' => false, 'error' => "Directory not found: {$dir}"], 422);
        }

        try {
            $result = $importer->import($dir);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }

        $response = $this->loadProject($dir, $loader, $recent);

        $payload = $response->getData(true);
        if (($payload['ok'] ?? false) === true) {
            $payload['data']['created'] = $result['created'];
            $response->setData($payload);
        }

        return $response;
    }

    private function loadProject(
        string $dir,
        ProjectLoader $loader,
        RecentProjects $recent,
    ): JsonResponse {
        try {
            $manifest = $loader->load($dir);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }

        // Another project's documents must not be saved into this one.
        $previous = session('editor_project_dir');
        if (! is_string($previous) || $previous === '' || realpath($previous) !== realpath($dir)) {
            session()->forget(['editor_active_document', 'editor_active_ui', 'editor_active_panel_layout']);
        }
        session(['editor_project_dir' => $dir]);

        // Remember it for the "Recent Projects" menu (survives restarts).
        $recent->add($dir, $manifest->name);

        try {
            $components = app(ProjectCodeLoader::class)->open($dir, $manifest);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }

        // Clear singletons to rebuild with new project
        app()->forgetInstance(EditorContext::class);
        app()->forgetInstance(EditorCommandBus::class);

        return response()->json([
            'ok' => true,
            'data' => [
                'manifest' => $manifest->toArray(),
                'components' => $components,
                'projectDir' => $dir,
            ],
        ]);
    }
}
