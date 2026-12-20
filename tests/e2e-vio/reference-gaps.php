<?php

declare(strict_types=1);

/*
 * The entity picker of a scene too large to load, and the guard that keeps a
 * workspace from writing over a file somebody else changed.
 *
 * Run through tests/e2e-vio/run.ps1 -Scenario reference-gaps.
 */

use PHPolygon\NativePhpVio\Ui\Scenario;

return function (Scenario $page): Generator {
    $project = (string) getenv('VIO_E2E_PROJECT');
    $page->assert($project !== '' && is_dir($project), 'VIO_E2E_PROJECT points at a project folder');

    // Lamp is on the first page of the tree, FarLever far beyond it.
    $entities = [['name' => 'Lamp', 'components' => [['_class' => 'PHPolygon\\Component\\SignalSwitch', 'channel' => 'on']]]];
    for ($i = 0; $i < 20100; $i++) {
        $entities[] = ['name' => "Filler_$i", 'components' => []];
    }
    $entities[] = ['name' => 'FarLever', 'components' => []];
    file_put_contents("$project/src/Scene/Big.scene.json", json_encode(['name' => 'Big', 'entities' => $entities]));
    $manifest = json_decode((string) file_get_contents("$project/phpolygon.project.json"), true);
    file_put_contents("$project/phpolygon.project.json", json_encode(['entryScene' => 'Big'] + $manifest));

    $dir = json_encode($project);
    $opened = yield $page->eval("const r = await fetch('/api/editor/project/open', {method: 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json'}, body: JSON.stringify({dir: $dir})}); return r.status");
    $page->assert($opened === 200, 'project/open answered 200');
    yield $page->run('location.href = "/"', 1.5);
    yield from $page->waitFor("document.querySelector('[data-testid=large-scene]') && document.body.innerText.includes('Lamp')", 60);

    $text = static fn (string $label): string => "[...document.querySelectorAll('button, span, div')].filter(e => e.childElementCount === 0 && e.textContent.trim() === '$label')[0]";

    yield $page->eval($text('Lamp').'.click(); return true');
    yield from $page->waitFor("document.querySelector('[data-testid=entity-ref] [data-testid=entity-picker-toggle]')", 30);
    yield $page->eval("document.querySelector('[data-testid=entity-ref] [data-testid=entity-picker-toggle]').click(); return true");
    yield from $page->waitFor("document.querySelector('[data-testid=entity-picker-search]')");
    yield $page->eval("const i = document.querySelector('[data-testid=entity-picker-search]'); i.value = 'farlev'; i.dispatchEvent(new Event('input', {bubbles: true})); return true");
    $result = "[...document.querySelectorAll('[data-testid=entity-picker-result]')].find(e => e.textContent.trim() === 'FarLever')";
    yield from $page->waitFor($result, 30);
    yield $page->eval("$result.click(); return true");
    // The inspected entity stays, and names the target outside the page.
    yield from $page->waitFor("document.querySelector('[data-testid=entity-ref] [data-testid=entity-picker-toggle]')?.textContent.trim() === 'FarLever'", 30);

    // A sound written here, then changed outside, is not replaced without asking.
    yield $page->eval($text('Audio').'.click(); return true');
    $export = "[...document.querySelectorAll('button')].find(e => e.textContent.trim() === 'Export .wav')";
    yield from $page->waitFor($export);
    yield $page->eval("$export.click(); return true");
    yield from $page->waitFor("document.body.innerText.includes('Saved audio/sfx.wav')", 30);
    $file = "$project/assets/audio/sfx.wav";
    $page->assert(is_file($file), 'the sound was written');
    file_put_contents($file, 'changed outside');

    yield $page->eval("$export.click(); return true");
    yield from $page->waitFor("document.querySelector('[role=dialog]')?.innerText.includes('Overwrite audio')", 30);
    yield $page->eval("[...document.querySelectorAll('[role=dialog] button')].find(e => e.textContent.trim() === 'Cancel').click(); return true");
    yield from $page->waitFor("document.body.innerText.includes('Not saved')", 30);
    $page->assert(file_get_contents($file) === 'changed outside', 'declining leaves the file alone');
};
