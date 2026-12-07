<?php

declare(strict_types=1);

/* The editor works when it is loaded straight into 2D mode (the mode comes from localStorage). */

use PHPolygon\NativePhpVio\Ui\Scenario;

return function (Scenario $page): Generator {
    $project = (string) getenv('VIO_E2E_PROJECT');
    $dir = json_encode($project);
    $opened = yield $page->eval("const r = await fetch('/api/editor/project/open', {method: 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json'}, body: JSON.stringify({dir: $dir})}); return r.status");
    $page->assert($opened === 200, 'project/open answered 200');
    yield $page->eval("localStorage.setItem('phpolygon-editor:scene-mode:MainScene', '2d'); return true");
    yield $page->run('location.href = "/"', 1.5);
    yield from $page->waitFor("document.body.innerText.includes('Scene: MainScene')", 30);
    yield from $page->waitFor("document.body.innerText.includes('CameraRig')");
    $alive = yield $page->eval('return document.readyState');
    $page->assert($alive === 'complete', 'page alive in 2D mode, readyState=' . var_export($alive, true));
};
