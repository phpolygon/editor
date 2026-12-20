<?php

declare(strict_types=1);

/*
 * 2D/3D toggle on a loaded scene, both ways, and persisted across a reload. Mirrors the Playwright test
 * "2D/3D mode toggle persists per scene via localStorage".
 */

use PHPolygon\NativePhpVio\Ui\Scenario;

return function (Scenario $page): Generator {
    $project = (string) getenv('VIO_E2E_PROJECT');
    $dir = json_encode($project);
    $mode = "localStorage.getItem('phpolygon-editor:scene-mode:MainScene')";
    $click = fn (string $label) => "setTimeout(() => [...document.querySelectorAll('button')].find(e => e.textContent.trim() === '$label').click(), 0); return true";

    $opened = yield $page->eval("const r = await fetch('/api/editor/project/open', {method: 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json'}, body: JSON.stringify({dir: $dir})}); return r.status");
    $page->assert($opened === 200, 'project/open answered 200');
    yield $page->run('location.href = "/"', 1.5);
    yield from $page->waitFor("document.body.innerText.includes('Scene: MainScene')", 30);

    // Deferred clicks, so tearing a viewport down cannot hold up the probe's answer.
    foreach (['2D' => '2d', '3D' => '3d'] as $label => $stored) {
        yield $page->eval($click($label));
        yield from $page->waitFor("$mode === '$stored'");
        yield $page->sleep(1.0);   // let the new viewport mount; the page must still answer
    }
    yield $page->eval($click('2D'));
    yield from $page->waitFor("$mode === '2d'");

    yield $page->run('location.reload()', 1.5);
    yield from $page->waitFor("document.body.innerText.includes('Scene: MainScene')", 30);
    yield from $page->waitFor("$mode === '2d'");
};
