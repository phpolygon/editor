<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Tests\Command;

use PHPolygon\Component\Transform3D;
use PHPolygon\Scene\EntityDeclaration;
use PHPolygon\Scene\Prefab;
use PHPolygon\Scene\SceneBuilder;

/** A prefab for EntityReferenceTest. */
class FlattenedCrate extends Prefab
{
    public function build(SceneBuilder $builder): EntityDeclaration
    {
        return $builder->entity('Crate')->with(new Transform3D);
    }
}
