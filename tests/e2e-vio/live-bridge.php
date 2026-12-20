<?php

declare(strict_types=1);

/*
 * The window's half of the live MCP end-to-end test: the page only watches, while
 * live-mcp.php drives it from outside through the MCP stdio server. Every wait
 * here is satisfied by a command of that script, without a reload of the page.
 *
 * Run through tests/e2e-vio/run.ps1 -Scenario live-mcp.
 */

use PHPolygon\NativePhpVio\Ui\Scenario;

return function (Scenario $page): Generator {
    $project = (string) getenv('VIO_E2E_PROJECT');
    $ready = (string) getenv('VIO_E2E_READY');
    $dir = json_encode($project);
    $opened = yield $page->eval("const r = await fetch('/api/editor/project/open', {method: 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json'}, body: JSON.stringify({dir: $dir})}); return r.status");
    $page->assert($opened === 200, 'project/open answered 200');
    yield $page->run('location.href = "/"', 1.5);
    yield from $page->waitFor("document.body.innerText.includes('Scene: MainScene')", 30);
    yield from $page->waitFor("document.body.innerText.includes('CameraRig')");
    yield $page->sleep(1.0);   // let the initial load finish
    yield $page->eval('window.__sinceStart = true; return true');
    $external = yield $page->eval("const r = await fetch('/api/editor/external', {method: 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json'}, body: JSON.stringify({tool: 'editor_status'})}); return r.status");
    $page->assert($external === 404, 'the bridge route is closed to the page');
    file_put_contents($ready, 'ready');

    // An entity created from outside shows up, and the scene counts as unsaved.
    yield from $page->waitFor("document.body.innerText.includes('FromMcp')", 60);
    yield from $page->waitFor("document.querySelector('[title=\"Unsaved changes\"]')");

    // The user adds a Box; the script looks for it.
    yield from $page->waitFor(
        "[...document.querySelectorAll('[role=menuitem]')].some(e => e.textContent.trim() === 'Box')",
        20,
        "[...document.querySelectorAll('button')].find(e => e.textContent.trim() === 'Create').click()",
    );
    yield $page->eval("[...document.querySelectorAll('[role=menuitem]')].find(e => e.textContent.trim() === 'Box').click(); return true");

    // The script saves the scene: the marker goes away.
    yield from $page->waitFor("!document.querySelector('[title=\"Unsaved changes\"]')", 60);
    $kept = yield $page->eval("return document.body.innerText.includes('FromMcp') && window.__sinceStart === true");
    $page->assert($kept === true, 'refused commands changed nothing and the page was never reloaded');

    // A UI layout built from outside appears in the UI workspace.
    yield $page->eval("[...document.querySelectorAll('button')].find(e => e.textContent.trim() === 'UI').click(); return true");
    yield from $page->waitFor("document.body.innerText.includes('McpLayout') && document.body.innerText.includes('Label')", 60);
    yield $page->eval("[...document.querySelectorAll('button')].find(e => e.textContent.trim() === 'Scene').click(); return true");

    yield from $page->waitFor("document.body.innerText.includes('LastFromMcp')", 60);

    // A material written from outside shows up in the asset browser.
    yield from $page->waitFor("document.body.innerText.includes('materials')", 60);

    // The script switches the window to another project and builds a scene there.
    yield from $page->waitFor("document.body.innerText.includes('Scene: OtherScene') && document.body.innerText.includes('InOtherProject')", 60);
    $gone = yield $page->eval("return !document.body.innerText.includes('CameraRig')");
    $page->assert($gone === true, 'nothing of the previous project is left in the hierarchy');
    $same = yield $page->eval('return window.__sinceStart === true');
    $page->assert($same === true, 'still the same page');
};
