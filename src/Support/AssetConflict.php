<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Support;

use RuntimeException;

/** A save that would have overwritten a change the caller has not seen. */
final class AssetConflict extends RuntimeException {}
