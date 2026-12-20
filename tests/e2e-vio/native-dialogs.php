<?php

declare(strict_types=1);

/*
 * End-to-end check that the dialog endpoints reach the vio driver (and not NativePHP's Electron client).
 * Run headless only: the driver then answers every dialog as cancelled without opening it, which the
 * editor reports as 422. A dialog that never reaches the driver answers 503.
 *
 * Run through tests/e2e-vio/run.ps1 -Scenario native-dialogs.
 */

use PHPolygon\NativePhpVio\Ui\Scenario;

return function (Scenario $page): Generator {
    yield from $page->waitFor('document.readyState === "complete"', 30);

    foreach (['project/open-dialog', 'project/import-dialog', 'project/pick-folder', 'assets/browse'] as $endpoint) {
        $status = yield $page->eval("const r = await fetch('/api/editor/$endpoint', {method: 'POST', headers: {'Accept': 'application/json'}}); return r.status");
        $page->assert($status === 422, "$endpoint reached the driver: ".var_export($status, true));
    }
};
