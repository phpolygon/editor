<?php

declare(strict_types=1);

/*
 * The long-lived window against two projects with the SAME scene class, then a
 * scene file that changes on disk. PHP cannot redeclare a class, so both used to
 * end the worker or show and save outdated content.
 *
 * Run through tests/e2e-vio/run.ps1 -Scenario project-switch.
 */

use PHPolygon\NativePhpVio\Ui\Scenario;

return function (Scenario $page): Generator {
    $a = (string) getenv('VIO_E2E_PROJECT');
    $b = dirname($a).'/other-project';
    @mkdir($b.'/src/Scene', 0777, true);
    copy("$a/phpolygon.project.json", "$b/phpolygon.project.json");
    $source = (string) file_get_contents("$a/src/Scene/MainScene.php");
    file_put_contents("$b/src/Scene/MainScene.php", str_replace("'Origin'", "'OnlyInB'", $source));

    $post = static fn (string $url, array $body): string => "const r = await fetch('$url', {method: 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json'}, body: JSON.stringify(".json_encode($body).')}); return r.status';
    $open = static fn (string $dir): string => $post('/api/editor/project/open', ['dir' => $dir]);
    $command = static fn (string $name, array $args = []): string => $post('/api/editor/command', ['command' => $name, 'args' => (object) $args]);

    $page->assert((yield $page->eval($open($a))) === 200, 'project A opens');
    yield $page->run('location.href = "/"', 1.5);
    yield from $page->waitFor("document.body.innerText.includes('Scene: MainScene') && document.body.innerText.includes('Origin')", 30);

    $page->assert((yield $page->eval($open($b))) === 200, 'project B opens');
    yield $page->run('location.reload()', 1.5);
    yield from $page->waitFor("document.body.innerText.includes('OnlyInB')", 60);
    $gone = yield $page->eval("return !document.body.innerText.includes('Origin')");
    $page->assert($gone === true, 'nothing of project A is left');

    $page->assert((yield $page->eval($command('create_entity', ['name' => 'AddedInB']))) === 200, 'B is edited');
    $page->assert((yield $page->eval($command('save_scene'))) === 200, 'B is saved');
    $saved = (string) file_get_contents("$b/src/Scene/MainScene.php");
    $page->assert(str_contains($saved, 'OnlyInB') && str_contains($saved, 'AddedInB') && ! str_contains($saved, 'Origin'), "B holds B's content");
    $page->assert((string) file_get_contents("$a/src/Scene/MainScene.php") === $source, 'A is untouched');

    file_put_contents("$b/src/Scene/MainScene.php", str_replace("'OnlyInB'", "'ChangedOnDisk'", $saved));
    $page->assert((yield $page->eval($command('load_scene', ['sceneName' => 'MainScene']))) === 200, 'the changed scene loads');
    yield $page->run('location.reload()', 1.5);
    yield from $page->waitFor("document.body.innerText.includes('ChangedOnDisk')", 60);
};
