<?php

namespace App\Mcp\Tools;

use App\Mcp\Window\WindowRouter;
use Composer\InstalledVersions;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Support\Path;
use PHPolygon\Editor\Window\DocumentState;
use PHPolygon\Editor\Window\UnsavedGuard;

#[Name('editor_status')]
#[Description('Current state of this MCP editor session: open project, engine versions, active scene, UI layout and panel layout, and whether they have unsaved changes. "mode" is "window" when calls act on the running editor window (the documents the user sees), else "standalone".')]
class StatusTool extends Tool
{
    private const ENGINE_PACKAGE = 'phpolygon/phpolygon';

    /** Runs in the editor window when one is running, else here. */
    public function handle(Request $request): Response
    {
        return app(WindowRouter::class)->run('editor_status', [], false, fn () => $this->local($request));
    }

    public function local(Request $request): Response
    {
        // Inside the window the call arrives over the bridge.
        $inWindow = request()->attributes->get('nativephp-vio.bridge') === true;
        $guard = app(UnsavedGuard::class);
        $context = app(EditorContext::class);
        $open = $context->projectDir !== ''
            && is_file(Path::join($context->projectDir, 'phpolygon.project.json'));

        $scene = $context->getActiveDocument();
        $widgets = $context->getActiveWidgetDocument();
        $panels = $context->getActivePanelLayout();

        return Response::text(json_encode([
            'mode' => $inWindow ? WindowRouter::WINDOW : WindowRouter::STANDALONE,
            'projectOpen' => $open,
            'project' => $open ? [
                'dir' => $context->projectDir,
                'name' => $context->manifest->name,
                'version' => $context->manifest->version,
                'engineConstraint' => $context->manifest->engineVersion,
                'installedEngineVersion' => $this->projectEngineVersion($context->projectDir),
            ] : null,
            'editorEngineVersion' => InstalledVersions::isInstalled(self::ENGINE_PACKAGE)
                ? InstalledVersions::getPrettyVersion(self::ENGINE_PACKAGE)
                : null,
            'activeScene' => $scene === null ? null : [
                'name' => $scene->getName(),
                'entityCount' => count($scene->getEntities()),
                'unsaved' => $inWindow ? $guard->unsaved($context, 'scene') : $scene->isDirty(),
                'canUndo' => $scene->canUndo(),
                'canRedo' => $scene->canRedo(),
            ],
            'activeUiLayout' => $widgets === null ? null : [
                'name' => $widgets->getName(),
                'unsaved' => $inWindow ? $guard->unsaved($context, 'ui') : DocumentState::isUnsaved($context, 'ui'),
            ],
            'activePanelLayout' => $panels === null ? null : [
                'name' => $panels->getName(),
                'unsaved' => $inWindow ? $guard->unsaved($context, 'panel') : DocumentState::isUnsaved($context, 'panel'),
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** The engine version installed in the game project itself, if any. */
    private function projectEngineVersion(string $projectDir): ?string
    {
        $file = Path::join($projectDir, 'vendor/composer/installed.json');
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $packages = is_array($data) && is_array($data['packages'] ?? null) ? $data['packages'] : [];

        foreach ($packages as $package) {
            if (is_array($package) && ($package['name'] ?? null) === self::ENGINE_PACKAGE) {
                return is_string($package['version'] ?? null) ? $package['version'] : null;
            }
        }

        return null;
    }
}
