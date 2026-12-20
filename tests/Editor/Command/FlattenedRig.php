<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Tests\Command;

use PHPolygon\Component\SignalSwitch;
use PHPolygon\Scene\EntityDeclaration;
use PHPolygon\Scene\Prefab;
use PHPolygon\Scene\SceneBuilder;

/** A prefab with a reference between its own parts, for EntityReferenceTest. */
class FlattenedRig extends Prefab
{
    public function build(SceneBuilder $builder): EntityDeclaration
    {
        $builder->beginDocument();
        $rig = $builder->entity('Rig');
        $rig->child('Lever')->sourceId(1);
        $rig->child('Lamp')->with(new SignalSwitch(source: 1));
        $builder->endDocument();

        return $rig;
    }
}
