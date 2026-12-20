<?php

namespace App\Mcp\Tools;

use Composer\InstalledVersions;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Support\Path;

#[Name('editor_status')]
#[Description('Current state of this MCP editor session: open project, engine versions, active scene, UI layout and panel layout, and whether they have unsaved changes. This process is independent of any running editor window.')]
class StatusTool extends Tool
{
    private const ENGINE_PACKAGE = 'phpolygon/phpolygon';

    public function handle(Request $request): Response
    {
        $context = app(EditorContext::class);
        $open = $context->projectDir !== ''
            && is_file(Path::join($context->projectDir, 'phpolygon.project.json'));

        $scene = $context->getActiveDocument();
        $widgets = $context->getActiveWidgetDocument();
        $panels = $context->getActivePanelLayout();

        return Response::text(json_encode([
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
                'unsaved' => $scene->isDirty(),
                'canUndo' => $scene->canUndo(),
                'canRedo' => $scene->canRedo(),
            ],
            'activeUiLayout' => $widgets === null ? null : [
                'name' => $widgets->getName(),
                'unsaved' => $this->differsFromFile(
                    Path::join($context->getUiDir(), $widgets->getName().'.ui.json'),
                    $widgets->toFileArray(),
                ),
            ],
            'activePanelLayout' => $panels === null ? null : [
                'name' => $panels->getName(),
                'unsaved' => $this->differsFromFile(
                    Path::join($context->getPanelLayoutsDir(), $panels->getName().'.layout.json'),
                    $panels->toArray(),
                ),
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

    /**
     * Layout documents carry no dirty flag, so "unsaved" is answered by
     * comparing them with what is on disk.
     *
     * @param  array<string, mixed>  $current
     */
    private function differsFromFile(string $path, array $current): bool
    {
        if (! is_file($path)) {
            return true;
        }

        return json_decode((string) file_get_contents($path), true)
            != json_decode((string) json_encode($current), true);
    }
}
