<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Http\Client\Response;
use Mockery;
use Native\Desktop\Client\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A desktop driver replaces NativePHP's client in the container. The dialog endpoints have to talk to that
 * client; Dialog::new() in released nativephp/desktop would build its own one and miss it.
 */
final class NativeDialogTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function dialogEndpoints(): iterable
    {
        yield 'open project' => ['/api/editor/project/open-dialog'];
        yield 'import project' => ['/api/editor/project/import-dialog'];
        yield 'pick folder' => ['/api/editor/project/pick-folder'];
        yield 'browse asset' => ['/api/editor/assets/browse'];
    }

    #[DataProvider('dialogEndpoints')]
    public function test_the_dialog_uses_the_bound_client(string $endpoint): void
    {
        $response = Mockery::mock(Response::class);
        $response->shouldReceive('json')->with('result')->andReturn(null);   // cancelled
        $client = Mockery::mock(Client::class);
        $client->shouldReceive('post')->once()->with('dialog/open', Mockery::type('array'))->andReturn($response);
        $this->app->instance(Client::class, $client);

        $this->postJson($endpoint)->assertStatus(422);
    }
}
