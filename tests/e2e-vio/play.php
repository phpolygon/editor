<?php

declare(strict_types=1);

/*
 * Play button end to end under the vio driver: the editor spawns the game with its own PHP runtime from
 * the Laravel worker thread, the game opens a vio context and mirrors an entity, the editor shows it,
 * and Stop ends the process.
 *
 * Run through tests/e2e-vio/run.ps1; the project folder arrives in VIO_E2E_PROJECT.
 */

use PHPolygon\NativePhpVio\Ui\Scenario;

return function (Scenario $page): Generator {
    $project = (string) getenv('VIO_E2E_PROJECT');
    $page->assert($project !== '' && is_dir($project), 'VIO_E2E_PROJECT points at a project folder');

    // A stand-in game: no engine install needed, but it uses the runtime the way a game does.
    is_dir("$project/vendor") || mkdir("$project/vendor");
    file_put_contents("$project/vendor/autoload.php", "<?php\n");
    file_put_contents("$project/game.php", <<<'PHP'
        <?php
        require __DIR__ . '/vendor/autoload.php';
        $vio = vio_create('auto', ['width' => 64, 'height' => 64, 'headless' => true]);
        file_put_contents(__DIR__ . '/game.json', json_encode(['pid' => getmypid(), 'binary' => PHP_BINARY, 'backend' => $vio ? vio_backend_name($vio) : null]));
        echo "probe game running\n";
        file_put_contents((string) getenv('PHPOLYGON_EDITOR_SYNC'), json_encode(['entities' => [['id' => 1, 'name' => 'LiveProbeEntity', 'components' => []]]]));
        for ($i = 0; $i < 600; $i++) {   // ends by itself after a minute if Stop fails
            usleep(100_000);
        }
        PHP);

    $dir = json_encode($project);
    $opened = yield $page->eval("const r = await fetch('/api/editor/project/open', {method: 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json'}, body: JSON.stringify({dir: $dir})}); return r.status");
    $page->assert($opened === 200, 'project/open answered 200 (got ' . var_export($opened, true) . ')');
    yield $page->run('location.href = "/"', 1.5);
    yield from $page->waitFor("document.body.innerText.includes('Scene: MainScene')", 30);

    $button = static fn (string $label): string => "[...document.querySelectorAll('button')].find(e => e.textContent.trim() === '$label')";
    yield from $page->waitFor($button('Play'));
    yield $page->eval($button('Play') . '.click(); return true');
    // The live view is the 3D viewport; this badge appears only once the game's world has arrived there.
    yield from $page->waitFor("document.body.innerText.includes('running game (read-only)')", 30);

    $game = json_decode((string) file_get_contents("$project/game.json"), true);
    $page->assert(strcasecmp(realpath($game['binary']), realpath(PHP_BINARY)) === 0, "the game runs on the editor's PHP (got {$game['binary']})");
    $page->assert(is_string($game['backend']), 'the game opened a vio context');
    $alive = static fn (): bool => str_contains((string) shell_exec('tasklist /NH /FI "PID eq ' . (int) $game['pid'] . '"'), (string) $game['pid']);
    $page->assert($alive(), 'the game process is running');

    yield $page->eval($button('Stop') . '.click(); return true');
    yield from $page->waitFor($button('Play'), 30);
    // The button flips at once; the supervising command needs a moment to end the process.
    for ($end = microtime(true) + 10; $alive() && microtime(true) < $end;) {
        yield $page->sleep(0.2);
    }
    $page->assert(!$alive(), 'Stop ended the game process');
};
