<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPolygon\Editor\EditorContext;
use PHPolygon\Editor\SceneDocument;
use Tests\TestCase;

/** The Apply-to-Entity guard is silent when this request fails, so it goes through the real route. */
class ComponentRevisionEndpointTest extends TestCase
{
    private const SWITCH = 'PHPolygon\\Component\\SignalSwitch';

    private function revision(mixed $properties): string
    {
        $response = $this->postJson('/api/editor/command', [
            'command' => 'get_component_revision',
            'args' => ['entity' => 'Lamp', 'components' => [self::SWITCH => $properties]],
        ])->assertOk();

        return $response->json('data.revision');
    }

    public function test_both_shapes_of_the_request_see_a_change(): void
    {
        $document = new SceneDocument(['name' => 'guard', 'entities' => [
            ['name' => 'Lamp', 'components' => [['_class' => self::SWITCH, 'channel' => 'on']]],
        ]]);
        $this->app->make(EditorContext::class)->setActiveDocument($document);

        $whole = $this->revision(null);
        $one = $this->revision(['channel']);

        $document->updateProperty('Lamp', self::SWITCH, 'channel', 'off');

        $this->assertNotSame($whole, $this->revision(null));
        $this->assertNotSame($one, $this->revision(['channel']));
    }
}
