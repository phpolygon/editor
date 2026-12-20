<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Http\Client\Response;
use Illuminate\Testing\TestResponse;
use Mockery;
use Native\Desktop\Client\Client;
use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\Project\ProjectManifest;
use PHPolygon\Editor\Registry\ComponentRegistry;
use PHPolygon\Editor\Registry\SystemRegistry;
use PHPolygon\Scene\Transpiler\SceneTranspiler;
use Tests\TestCase;

/**
 * Picking a file for an asset property has to yield a reference the game can resolve: a path
 * relative to the project's assets folder that really exists there.
 */
final class BrowseAssetTest extends TestCase
{
    private string $work;

    protected function setUp(): void
    {
        parent::setUp();
        $this->work = str_replace('\\', '/', sys_get_temp_dir()).'/editor-browse-'.bin2hex(random_bytes(5));
        mkdir($this->work.'/project/assets/textures', 0777, true);
        mkdir($this->work.'/outside', 0777, true);

        $this->app->instance(EditorContext::class, new EditorContext(
            manifest: new ProjectManifest(
                name: 'Browse',
                version: '0.0.0',
                engineVersion: '*',
                scenesPath: 'src/Scene',
                assetsPath: 'assets',
                psr4Roots: [],
                entryScene: '',
            ),
            components: $this->app->make(ComponentRegistry::class),
            systems: $this->app->make(SystemRegistry::class),
            transpiler: $this->app->make(SceneTranspiler::class),
            projectDir: $this->work.'/project',
        ));
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->work, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->work);
        parent::tearDown();
    }

    private function pick(string $file): TestResponse
    {
        $response = Mockery::mock(Response::class);
        $response->shouldReceive('json')->with('result')->andReturn([$file]);
        $client = Mockery::mock(Client::class);
        $client->shouldReceive('post')->andReturn($response);
        $this->app->instance(Client::class, $client);

        return $this->postJson('/api/editor/assets/browse');
    }

    private function file(string $relative, string $contents): string
    {
        $path = $this->work.'/'.$relative;
        is_dir(dirname($path)) || mkdir(dirname($path), 0777, true);
        file_put_contents($path, $contents);

        return $path;
    }

    public function test_a_file_inside_the_assets_folder_is_referenced_in_place(): void
    {
        $file = $this->file('project/assets/textures/hero.png', 'hero');

        $this->pick($file)->assertOk()
            ->assertJsonPath('data.path', 'textures/hero.png')
            ->assertJsonPath('data.copied', false);
    }

    public function test_an_outside_file_is_copied_into_the_matching_assets_folder(): void
    {
        foreach (['hero.PNG' => 'textures', 'jump.wav' => 'audio', 'ui.ttf' => 'fonts'] as $name => $folder) {
            $this->pick($this->file('outside/'.$name, $name))->assertOk()
                ->assertJsonPath('data.path', $folder.'/'.$name)
                ->assertJsonPath('data.copied', true);

            $this->assertStringEqualsFile($this->work.'/project/assets/'.$folder.'/'.$name, $name);
        }
    }

    public function test_a_different_file_of_the_same_name_is_never_overwritten(): void
    {
        $existing = $this->file('project/assets/textures/hero.png', 'old');
        $picked = $this->file('outside/hero.png', 'new');

        $this->pick($picked)->assertOk()->assertJsonPath('data.path', 'textures/hero-2.png');
        // Picking it again reuses the copy instead of piling up duplicates.
        $this->pick($picked)->assertOk()
            ->assertJsonPath('data.path', 'textures/hero-2.png')
            ->assertJsonPath('data.copied', false);

        $this->assertStringEqualsFile($existing, 'old');
        $this->assertStringEqualsFile($this->work.'/project/assets/textures/hero-2.png', 'new');
        $this->assertFileDoesNotExist($this->work.'/project/assets/textures/hero-3.png');
    }

    public function test_an_outside_file_of_an_unknown_type_is_refused(): void
    {
        $this->pick($this->file('outside/level.blend', 'x'))->assertStatus(422)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('error', 'level.blend is outside the assets folder and its type cannot be imported automatically. Copy it into the project\'s assets folder first, then select it.');
    }
}
