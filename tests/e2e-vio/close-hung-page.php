<?php

declare(strict_types=1);

/* A page that no longer answers must not make the window unclosable. */

use PHPolygon\NativePhpVio\Ui\Scenario;

return function (Scenario $page): Generator {
    yield $page->run('setTimeout(() => { for (;;) {} }, 0)', 1.0);
    $page->expectClose();
    $page->assert($page->requestClose() === false, 'the page is asked first');
    yield $page->sleep(10.0);
    $page->assert(false, 'a hung page kept the window open');
};
