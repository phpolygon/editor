<?php

declare(strict_types=1);

/*
 * The menu bar NativeAppServiceProvider builds, in the real window: the link item navigates, the Close
 * role goes through the unsaved-changes guard. Items are chosen through the platform's menu path; keyboard
 * accelerators are not covered (that needs real input).
 */

use PHPolygon\NativePhpVio\Ui\Scenario;

return function (Scenario $page): Generator {
    $project = (string) getenv('VIO_E2E_PROJECT');
    $dir = json_encode($project);
    $opened = yield $page->eval("const r = await fetch('/api/editor/project/open', {method: 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json'}, body: JSON.stringify({dir: $dir})}); return r.status");
    $page->assert($opened === 200, 'project/open answered 200');
    yield $page->run('location.href = "/"', 1.5);
    yield from $page->waitFor("document.body.innerText.includes('Scene: MainScene')", 30);

    yield $page->eval('window.__marker = 1; return true');
    $page->assert($page->menu('Open Project...'), 'the link item exists');
    yield from $page->waitFor("window.__marker === undefined && document.body.innerText.includes('Scene: MainScene')", 30);

    $page->assert($page->menu('Undo'), 'the Edit role items exist');
    $page->assert(!$page->menu('No Such Item'), 'an unknown label is reported');

    $page->expectClose();
    $page->assert($page->menu('Close'), 'the Window > Close item exists');
    yield $page->sleep(10.0);
    $page->assert(false, 'the Close menu item did not close a clean window');
};
