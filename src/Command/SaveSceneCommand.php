<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Command;

use PHPolygon\Component\Transform3D;
use PHPolygon\Editor\Command\Meta\Arg;
use PHPolygon\Editor\Command\Meta\CommandInfo;
use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Project\ProjectCode;
use PHPolygon\Editor\Scene\DeclarativeSceneFile;
use PHPolygon\Editor\Scene\DroppedPropertyDetector;
use PHPolygon\Editor\Scene\PrefabFlattener;
use PHPolygon\Editor\Scene\SceneOrigin;
use PHPolygon\Editor\Scene\SceneRoundTripCheck;
use PHPolygon\Editor\Scene\SceneTwin;
use PHPolygon\Editor\SceneDocument;
use PHPolygon\Editor\Support\JsonFile;
use PHPolygon\Editor\Support\Path;
use RuntimeException;

/**
 * Write the active scene to disk.
 *
 * `flatten: true` expands prefab references into the entities they produce
 * instead of writing the references. It is a projection of the document, never
 * a change to it: the document keeps its references, so the editor still shows
 * instances and a later plain save restores the compact form. Use it for a
 * build that should not re-run every prefab's build() at start-up, or for a
 * scene handed somewhere the prefab sources are not.
 */
#[CommandInfo('scene', 'Write the active scene to disk.')]
#[Arg('flatten', 'bool', default: false, description: 'Expand prefab references into their entities in the written file')]
class SaveSceneCommand implements CommandInterface
{
    /** @param array<string, mixed> $args */
    public function __construct(private readonly array $args = []) {}

    public function execute(EditorContext $context): array
    {
        $doc = $context->getActiveDocument();
        if ($doc === null) {
            throw new RuntimeException('No active scene document');
        }

        $data = $doc->toArray();
        $sceneName = is_string($data['name'] ?? null) ? $data['name'] : 'untitled';

        $flatten = ($this->args['flatten'] ?? false) === true;
        $flattened = null;
        if ($flatten) {
            /** @var list<array<string, mixed>> $entities */
            $entities = is_array($data['entities'] ?? null) ? array_values($data['entities']) : [];
            $flattened = PrefabFlattener::flatten($entities);
            $data['entities'] = $flattened['entities'];
        }
        $scenesDir = $context->getScenesDir();

        if (! is_dir($scenesDir)) {
            mkdir($scenesDir, 0755, true);
        }

        $origin = $doc->getOrigin();
        if ($origin !== null) {
            $this->assertMayOverwrite($origin);
            $path = $origin->path;
            $format = $origin->format;

            // Nothing to write: leave the file byte for byte as it is.
            if (! $flatten && is_file($path) && SceneOrigin::contentHash($doc->toArray()) === $origin->contentHash) {
                $doc->markClean();

                return ['saved' => $path, 'dirty' => false, 'format' => $format, 'unchanged' => true];
            }
        } else {
            // A document without a source file goes where its name says.
            $jsonPath = Path::join($scenesDir, $sceneName.'.scene.json');
            $className = str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $sceneName)));
            $format = is_file($jsonPath) ? SceneOrigin::JSON : SceneOrigin::PHP;
            $path = $format === SceneOrigin::JSON ? $jsonPath : Path::join($scenesDir, $className.'.php');
            if ($format === SceneOrigin::PHP) {
                $this->assertNewSceneFile($path, $scenesDir, is_string($data['_scene'] ?? null) ? $data['_scene'] : $className);
            }
        }

        // A scene loaded from an exported JSON snapshot is saved back as JSON,
        // not regenerated as a PHP class. PHP scenes stay the canonical source.
        if ($format === SceneOrigin::JSON) {
            // The class the game loads is written along with its JSON twin.
            $twin = SceneTwin::path($path, $data);
            $generated = null;
            if ($twin !== null) {
                $onDisk = json_decode((string) file_get_contents($path), true);
                $refusal = is_array($onDisk) ? SceneTwin::refusal($twin, $onDisk, $context) : null;
                if ($refusal !== null) {
                    throw new RuntimeException("Not saved: {$refusal}. Both files are unchanged.");
                }
                ['generated' => $generated] = $this->generate($context, $data);
            }

            JsonFile::write($path, $data);
            if ($twin !== null) {
                $this->writePhp($twin, $generated);
            }
            $this->saved($doc, $path, $format, $data);

            return $this->withFlattenReport(
                ['saved' => $path, 'dirty' => false, 'format' => 'json'] + ($twin === null ? [] : ['alsoSaved' => $twin]),
                $flattened,
            );
        }

        ['completed' => $completed, 'generated' => $generated, 'check' => $check] = $this->generate($context, $data);

        $this->writePhp($path, $generated);
        $this->saved($doc, $path, $format, $data);

        // Saving is the point where a component the generator cannot express
        // loses its values. Report it rather than let the next scene load come
        // back with an empty mesh graph or heightmap and no explanation.
        $dropped = DroppedPropertyDetector::detect($completed, $generated);

        $warning = DroppedPropertyDetector::describe($dropped);
        if ($check['changed'] !== []) {
            $warning = trim($warning.' Saved, but these values come back changed when the scene is loaded: '
                .implode('; ', array_slice($check['changed'], 0, 5)).'.');
        }

        return $this->withFlattenReport([
            'saved' => $path,
            'dirty' => false,
            'format' => 'php',
            'dropped' => $dropped,
            'warning' => $warning,
        ], $flattened);
    }

    /**
     * The PHP class for the scene data, verified by running it.
     *
     * @param  array<string, mixed>  $data
     * @return array{completed: array<string, mixed>, generated: string, check: array{lost: list<string>, changed: list<string>}}
     *
     * @throws RuntimeException when the class would lose data
     */
    private function generate(EditorContext $context, array $data): array
    {
        /** @var list<array<string, mixed>> $entities */
        $entities = is_array($data['entities'] ?? null) ? array_values($data['entities']) : [];
        $completed = $data;
        $completed['entities'] = $this->completePlacements($entities);
        $generated = $context->transpiler->fromArray($completed);

        // Run it before it replaces the file: a value this engine's generator
        // cannot write would otherwise be gone for good.
        $check = SceneRoundTripCheck::check($completed, $generated, $context->transpiler);
        if ($check['lost'] !== []) {
            throw new RuntimeException(
                'Not saved, the PHP scene would lose data: '.implode('; ', array_slice($check['lost'], 0, 5))
                .(count($check['lost']) > 5 ? ' and '.(count($check['lost']) - 5).' more' : '')
                .'. The file is unchanged. Updating phpolygon/phpolygon may fix this.'
            );
        }

        return ['completed' => $completed, 'generated' => $generated, 'check' => $check];
    }

    /**
     * @throws RuntimeException when the loaded file must not be rewritten
     */
    private function assertMayOverwrite(SceneOrigin $origin): void
    {
        $refusal = $origin->saveRefusal();
        if ($refusal !== null) {
            throw new RuntimeException("Not saved. {$refusal} The file is unchanged.");
        }

        clearstatcache(true, $origin->path);
        if (is_file($origin->path) && $origin->fileHash !== null && md5_file($origin->path) !== $origin->fileHash) {
            throw new RuntimeException(
                'Not saved. '.basename($origin->path).' changed on disk since it was loaded; load the scene again.'
            );
        }
    }

    /**
     * A document that was not loaded from a file must not replace hand-written
     * code, nor declare a class another file already declares.
     */
    private function assertNewSceneFile(string $path, string $scenesDir, string $class): void
    {
        if (is_file($path)) {
            $reason = DeclarativeSceneFile::handWritten((string) file_get_contents($path));
            if ($reason !== null) {
                throw new RuntimeException('Not saved. '.basename($path)." exists and {$reason}.");
            }

            return;
        }

        foreach (glob($scenesDir.DIRECTORY_SEPARATOR.'*.php') ?: [] as $file) {
            foreach (ProjectCode::declaredNames((string) file_get_contents($file)) as $name) {
                if (strcasecmp(ltrim($name, '\\'), $class) === 0) {
                    throw new RuntimeException('Not saved. '.basename($file)." already declares {$class}.");
                }
            }
        }
    }

    /** Keeps the line endings of the file being replaced. */
    private function writePhp(string $path, string $source): void
    {
        if (is_file($path) && str_contains((string) file_get_contents($path), "\r\n")) {
            $source = str_replace(["\r\n", "\n"], ["\n", "\r\n"], $source);
        }
        file_put_contents($path, $source);
    }

    /** @param  array<string, mixed>  $data  what the file now holds */
    private function saved(SceneDocument $doc, string $path, string $format, array $data): void
    {
        $doc->setOrigin(($doc->getOrigin() ?? new SceneOrigin($path, $format))->written($data));
        $doc->markClean();
    }

    /**
     * Give every prefab instance's Transform3D a position. Engine 0.178.0 writes
     * `->at(new Vec3(...))` for one without a position but forgets the import, so
     * the saved scene does not load.
     *
     * @param  list<array<string, mixed>>  $entities
     * @return list<array<string, mixed>>
     */
    private function completePlacements(array $entities): array
    {
        foreach ($entities as $i => $entity) {
            if (! is_string($entity['prefab'] ?? null) || ! is_array($entity['components'] ?? null)) {
                continue;
            }
            foreach ($entity['components'] as $j => $component) {
                if (($component['_class'] ?? null) === Transform3D::class) {
                    $entities[$i]['components'][$j] += ['position' => ['x' => 0.0, 'y' => 0.0, 'z' => 0.0]];
                }
            }
        }

        return $entities;
    }

    /**
     * Report what flattening did, including what it could NOT do: an instance
     * whose prefab cannot be built here stays a reference, and a file that
     * silently kept one would be a nasty surprise for whoever asked for a
     * self-contained scene.
     *
     * @param  array<string, mixed>  $result
     * @param  array{entities: list<array<string, mixed>>, expanded: int, skipped: list<string>}|null  $flattened
     * @return array<string, mixed>
     */
    private function withFlattenReport(array $result, ?array $flattened): array
    {
        if ($flattened === null) {
            return $result;
        }

        $result['flattened'] = $flattened['expanded'];
        $result['notFlattened'] = $flattened['skipped'];

        if ($flattened['skipped'] !== []) {
            $names = implode(', ', array_slice($flattened['skipped'], 0, 3));
            $more = count($flattened['skipped']) - 3;
            $result['warning'] = trim(
                ($result['warning'] ?? '').' Kept as prefab references (their prefabs cannot be built here): '
                .$names.($more > 0 ? " and {$more} more" : '').'.'
            );
        }

        return $result;
    }
}
