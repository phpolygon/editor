<?php

declare(strict_types=1);

/*
 * End-to-end scenario for the vio driver (real webview, real Laravel worker thread):
 * open project -> scene loads -> create a Box -> save it as a prefab -> the file is on disk.
 * Mirrors tests/e2e/editor-happy-path.spec.ts, which covers the same flow in Chromium.
 *
 * Run through tests/e2e-vio/run.ps1; the project folder arrives in VIO_E2E_PROJECT.
 */

use PHPolygon\NativePhpVio\Ui\Scenario;

return function (Scenario $page): Generator {
    $project = (string) getenv('VIO_E2E_PROJECT');
    $page->assert($project !== '' && is_dir($project), 'VIO_E2E_PROJECT points at a project folder');

    $dir = json_encode($project);
    $opened = yield $page->eval("const r = await fetch('/api/editor/project/open', {method: 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json'}, body: JSON.stringify({dir: $dir})}); return r.status");
    $page->assert($opened === 200, "project/open answered 200 (got " . var_export($opened, true) . ')');

    yield $page->run('location.href = "/"', 1.5);
    yield from $page->waitFor("document.body.innerText.includes('Scene: MainScene')", 30);
    yield from $page->waitFor("document.body.innerText.includes('CameraRig') && document.body.innerText.includes('Origin')");

    // Create > Box
    // A menu that is not open yet gets (re-)clicked; one that is open is left alone.
    yield from $page->waitFor(
        "[...document.querySelectorAll('[role=menuitem]')].some(e => e.textContent.trim() === 'Box')",
        20,
        "[...document.querySelectorAll('button')].find(e => e.textContent.trim() === 'Create').click()",
    );
    yield $page->eval("[...document.querySelectorAll('[role=menuitem]')].find(e => e.textContent.trim() === 'Box').click(); return true");
    yield from $page->waitFor("document.body.innerText.includes('Added box')");

    // Prefab > dialog > name > OK
    // Prefab is a menu; the JSON snapshot sits under "Legacy" since prefabs became PHP classes.
    yield from $page->waitFor(
        "[...document.querySelectorAll('[role=menuitem]')].some(e => e.textContent.includes('Save as JSON snapshot'))",
        20,
        "[...document.querySelectorAll('button')].find(e => e.textContent.trim() === 'Prefab').click()",
    );
    yield $page->eval("[...document.querySelectorAll('[role=menuitem]')].find(e => e.textContent.includes('Save as JSON snapshot')).click(); return true");
    yield from $page->waitFor("document.querySelector('[role=dialog] input, [role=dialog] textarea')");
    yield $page->eval("const i = document.querySelector('[role=dialog] input, [role=dialog] textarea'); Object.getOwnPropertyDescriptor(Object.getPrototypeOf(i), 'value').set.call(i, 'TestPrefab'); i.dispatchEvent(new Event('input', {bubbles: true})); [...document.querySelectorAll('[role=dialog] button')].find(e => e.textContent.trim() === 'OK').click(); return true");
    yield from $page->waitFor("/Saved prefab: TestPrefab/i.test(document.body.innerText)");

    $file = $project . '/assets/prefabs/TestPrefab.prefab.json';
    $page->assert(is_file($file), "prefab file written: $file");
    $json = json_decode((string) file_get_contents($file), true);
    $page->assert(($json['name'] ?? null) === 'TestPrefab', 'prefab name');
    $page->assert(($json['root']['name'] ?? null) === 'Box', 'prefab root is the Box');
    $classes = array_column($json['root']['components'] ?? [], '_class');
    $page->assert(in_array('PHPolygon\\Component\\MeshRenderer', $classes, true), 'prefab has a MeshRenderer');
};
