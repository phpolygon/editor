<?php

namespace App\Services;

use PHPolygon\Editor\Project\ProjectAutoloader;
use PHPolygon\Editor\Project\ProjectCode;
use PHPolygon\Editor\Project\ProjectManifest;
use PHPolygon\Editor\Registry\ComponentRegistry;
use PHPolygon\Editor\Scene\PrefabBaseline;
use PHPolygon\Editor\Support\Path;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Rendering\MaterialRegistry;

/** What opening a project does with its code, for the window and MCP alike. */
final class ProjectCodeLoader
{
    public function __construct(
        private readonly ProjectAutoloader $autoloader,
        private readonly ComponentRegistry $registry,
        private readonly IsolatedCommandRunner $isolated,
    ) {}

    /** @return array<string, mixed> the component schemas the project offers */
    public function open(string $dir, ProjectManifest $manifest): array
    {
        // Built from whatever was open before; the next project may reuse the ids.
        MeshRegistry::clear();
        MaterialRegistry::clear();
        PrefabBaseline::forget();
        $this->registry->clear();

        $this->autoloader->register($dir, $manifest->psr4Roots);

        if (ProjectCode::staleness($dir, $manifest->psr4Roots, Path::join($dir, $manifest->scenesPath)) === ProjectCode::STALE) {
            return $this->isolated->components(Path::normalize($dir));
        }

        foreach ($manifest->psr4Roots as $namespace => $path) {
            $fullPath = $dir.DIRECTORY_SEPARATOR.$path;
            if (is_dir($fullPath)) {
                $this->registry->scan($fullPath, $namespace);
            }
        }

        $engineComponents = base_path('vendor/phpolygon/phpolygon/src/Component');
        if (is_dir($engineComponents)) {
            $this->registry->scan($engineComponents, 'PHPolygon\\Component\\');
        }

        return $this->registry->toArray();
    }
}
