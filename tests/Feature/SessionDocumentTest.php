<?php

namespace Tests\Feature;

use App\Services\SessionDocument;
use PHPolygon\Editor\Scene\LargeScene;
use Tests\TestCase;

class SessionDocumentTest extends TestCase
{
    public function test_a_large_document_is_kept_beside_the_session(): void
    {
        config(['session.driver' => 'file']);
        $state = ['__doc' => 1, 'data' => ['entities' => array_fill(0, LargeScene::LIMIT + 1, ['name' => 'a'])]];
        $documents = new SessionDocument;

        $documents->store($state);
        $file = session('editor_active_document')['file'];
        $this->assertSame($state, $documents->load());

        $small = ['__doc' => 1, 'data' => ['entities' => []]];
        $documents->store($small);
        $this->assertFileDoesNotExist($file);
        $this->assertSame($small, session('editor_active_document'));
        $this->assertSame($small, $documents->load());
    }
}
