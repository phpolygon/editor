<?php

declare(strict_types=1);

/*
 * Closing with unsaved changes, in the real webview:
 *  - both refusal styles a page can use (preventDefault, returned string) keep the window open
 *  - the editor refuses the first close of a dirty scene and says so; the second close goes through
 */

use PHPolygon\NativePhpVio\Ui\Scenario;

return function (Scenario $page): Generator {
    $project = (string) getenv('VIO_E2E_PROJECT');
    $dir = json_encode($project);
    $opened = yield $page->eval("const r = await fetch('/api/editor/project/open', {method: 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json'}, body: JSON.stringify({dir: $dir})}); return r.status");
    $page->assert($opened === 200, 'project/open answered 200');
    yield $page->run('location.href = "/"', 1.5);
    yield from $page->waitFor("document.body.innerText.includes('Scene: MainScene')", 30);
    yield from $page->waitFor("document.body.innerText.includes('CameraRig')");

    // A handler that refuses by returning a string, then one that refuses with preventDefault.
    foreach (["window.onbeforeunload = () => { window.__asked = 'string'; return 'stay'; }",
        "window.onbeforeunload = null; window.__h = e => { window.__asked = 'prevent'; e.preventDefault(); }; window.addEventListener('beforeunload', window.__h)"] as $install) {
        yield $page->eval("window.__asked = null; $install; return true");
        $page->assert($page->requestClose() === false, 'the close is not immediate');
        yield from $page->waitFor('window.__asked !== null');
        yield $page->sleep(4.0);   // longer than the guard's timeout: an answered refusal must stick
        $alive = yield $page->eval('return window.__asked');
        $page->assert(is_string($alive), 'the window is still open after a refusal');
    }
    yield $page->eval("window.removeEventListener('beforeunload', window.__h); return true");

    // The editor's own guard: make the scene dirty.
    yield from $page->waitFor(
        "[...document.querySelectorAll('[role=menuitem]')].some(e => e.textContent.trim() === 'Box')",
        20,
        "[...document.querySelectorAll('button')].find(e => e.textContent.trim() === 'Create').click()",
    );
    yield $page->eval("[...document.querySelectorAll('[role=menuitem]')].find(e => e.textContent.trim() === 'Box').click(); return true");
    yield from $page->waitFor("document.body.innerText.includes('Added box')");

    $page->assert($page->requestClose() === false, 'first close of a dirty scene is not immediate');
    yield from $page->waitFor("document.body.innerText.includes('Unsaved changes')");

    $page->expectClose();
    $page->requestClose();
    yield $page->sleep(10.0);   // the window must be gone long before this ends
    $page->assert(false, 'the second close did not close the window');
};
