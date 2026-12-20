<?php

declare(strict_types=1);

/*
 * Live MCP end to end: starts `php artisan mcp:start editor` and a headless
 * editor window, then drives the window through the MCP server's stdio protocol.
 * live-bridge.php runs inside the window and checks what appears on screen.
 *
 *   php live-mcp.php <repo> <driver-bin> <work-dir> [<php.ini>]
 */

[, $repo, $driver, $work] = $argv;
$ini = $argv[4] ?? '';
$php = array_merge([PHP_BINARY], $ini !== '' ? ['-c', $ini] : []);
$project = str_replace('\\', '/', (string) getenv('VIO_E2E_PROJECT'));
$ready = $work.'/window-ready';
$bridgeDir = (string) getenv('NATIVEPHP_VIO_BRIDGE_DIR');
putenv("VIO_E2E_READY=$ready");

$mcp = proc_open([...$php, "$repo/artisan", 'mcp:start', 'editor'], [['pipe', 'r'], ['pipe', 'w'], ['file', "$work/mcp.err", 'w']], $pipes, $repo);
$window = null;
$failed = static function (string $message) use (&$mcp, &$window): never {
    fwrite(STDERR, "live-mcp failed: $message\n");
    foreach (array_filter([$window, $mcp]) as $process) {
        proc_terminate($process);
    }
    exit(1);
};
$check = static function (bool $ok, string $what, mixed $seen = null) use ($failed): void {
    if (! $ok) {
        $failed($what.($seen === null ? '' : ': '.json_encode($seen)));
    }
    echo "  ok  $what\n";
};

$id = 0;
$send = static function (array $message) use ($pipes): void {
    fwrite($pipes[0], json_encode(['jsonrpc' => '2.0'] + $message)."\n");
    fflush($pipes[0]);
};
$request = static function (string $method, array $params) use (&$id, $send, $pipes, $failed): array {
    $send(['id' => ++$id, 'method' => $method, 'params' => $params]);
    while (($line = fgets($pipes[1])) !== false) {
        $message = json_decode($line, true);
        if (($message['id'] ?? null) === $id) {
            return $message['result'] ?? $failed("$method: $line");
        }
    }

    return $failed("the MCP server closed during $method");
};
$tool = static function (string $name, array $arguments = []) use ($request): array {
    $result = $request('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);

    return ['text' => (string) ($result['content'][0]['text'] ?? ''), 'error' => (bool) ($result['isError'] ?? false)];
};
$command = static fn (string $name, array $arguments = []): array => $tool('editor_command', ['command' => $name, 'arguments' => json_encode((object) $arguments)]);
$status = static fn (): array => (array) json_decode($tool('editor_status')['text'], true);

$request('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'live-e2e', 'version' => '1']]);
$send(['method' => 'notifications/initialized']);
$check(($status()['mode'] ?? null) === 'standalone', 'without a window the server is standalone');

$window = proc_open([...$php, $driver, $repo, "--scenario=$repo/tests/e2e-vio/live-bridge.php", "--data-dir=$work/data",
    "--log=$work/driver.log", '--debug', '--headless'], [['pipe', 'r'], ['file', "$work/window.out", 'w'], ['file', "$work/window.err", 'w']], $windowPipes, $repo);

$waitFor = static function (Closure $condition, string $what) use (&$window, $failed, $work): void {
    $end = microtime(true) + 60;
    while (! $condition()) {
        if (microtime(true) > $end || ! proc_get_status($window)['running']) {
            $failed("$what\n".@file_get_contents("$work/window.err"));
        }
        usleep(200_000);
    }
    echo "  ok  $what\n";
};

$waitFor(fn () => is_file($ready), 'the window loaded the project');

// The port refuses strangers: no token, a wrong token, a browser's HTTP request.
$files = glob("$bridgeDir/*.json");
$check(count($files) === 1, 'the window announced one bridge', $files);
$info = json_decode((string) file_get_contents($files[0]), true);
foreach ([
    'a request without a token' => json_encode(['payload' => ['tool' => 'editor_status']])."\n",
    'a wrong token' => json_encode(['nonce' => 'n', 'auth' => str_repeat('0', 64)])."\n".json_encode(['payload' => ['tool' => 'editor_status']])."\n",
    'an HTTP request' => "POST / HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Type: text/plain\r\n\r\n{}\n",
] as $what => $bytes) {
    $stream = stream_socket_client('tcp://127.0.0.1:'.$info['port'], $errno, $error, 2.0);
    stream_set_timeout($stream, 5);
    fgets($stream);
    fwrite($stream, $bytes);
    $answer = (string) stream_get_contents($stream);
    $check($answer === '' && feof($stream), "$what is dropped without an answer", $answer);
    fclose($stream);
}

$now = $status();
$check(($now['mode'] ?? null) === 'window', 'the server switched to the window', $now);
$check(str_replace('\\', '/', (string) ($now['project']['dir'] ?? '')) === $project, 'it sees the window\'s project', $now);
$check(($now['activeScene']['name'] ?? null) !== null && $now['activeScene']['unsaved'] === false, 'and the scene the page loaded', $now);

$made = $command('create_entity', ['name' => 'FromMcp']);
$check(! $made['error'], 'create_entity runs in the window', $made);
$waitFor(fn () => str_contains($command('get_entity_hierarchy')['text'], 'box'), 'the Box the user created is visible to MCP');
$check(($status()['activeScene']['unsaved'] ?? null) === true, 'status reports the unsaved scene');

foreach (['load_scene' => ['sceneName' => 'MainScene'], 'create_scene' => ['name' => 'Other']] as $name => $arguments) {
    $refused = $command($name, $arguments);
    $check($refused['error'] && str_contains($refused['text'], 'unsaved changes'), "$name is refused while unsaved", $refused);
}
$other = $work.'/other-project';
@mkdir($other);
copy("$project/phpolygon.project.json", "$other/phpolygon.project.json");
$refused = $tool('editor_open_project', ['dir' => $other]);
$check($refused['error'] && str_contains($refused['text'], 'unsaved changes'), 'switching the project is refused while unsaved', $refused);

$saved = $command('save_scene');
$check(! $saved['error'], 'save_scene writes the window\'s scene', $saved);
$check(str_contains((string) file_get_contents("$project/src/Scene/MainScene.php"), 'FromMcp'), 'the scene file has the entity');
$check(($status()['activeScene']['unsaved'] ?? null) === false, 'the scene is saved now');

$layout = json_decode($command('create_ui_layout', ['name' => 'McpLayout'])['text'], true);
$added = $command('add_widget', ['parentId' => $layout['root']['_id'] ?? '', 'type' => 'Label']);
$check(! $added['error'], 'a UI layout is built in the window', $added);

sleep(3);   // the page switches to the UI workspace
$check(! $command('create_entity', ['name' => 'LastFromMcp'])['error'], 'last entity');
$check(! $command('save_scene')['error'], 'saved again');
$material = $command('save_material', ['material' => ['id' => 'mcp_red', 'albedo' => ['r' => 1, 'g' => 0, 'b' => 0]]]);
$check(! $material['error'], 'a material is written', $material);
$reloaded = $command('load_scene', ['sceneName' => 'MainScene']);
$check(! $reloaded['error'], 'load_scene is allowed once saved', $reloaded);

sleep(3);   // the page shows the new asset folder before the project changes
// Another project.
$command('save_ui_layout');
$switched = $tool('editor_open_project', ['dir' => $other]);
$check(! $switched['error'], 'the window switches to another project', $switched);
$created = $command('create_scene', ['name' => 'OtherScene']);
$check(! $created['error'], 'a scene is created there', $created);
$check(! $command('create_entity', ['name' => 'InOtherProject'])['error'], 'and filled by the next call');
$now = $status();
$check(str_ends_with(str_replace('\\', '/', (string) ($now['project']['dir'] ?? '')), 'other-project')
    && $now['activeScene']['name'] === 'OtherScene', 'the window stays on the new project across calls', $now);

$end = microtime(true) + 60;
while (($state = proc_get_status($window))['running'] && microtime(true) < $end) {
    usleep(200_000);
}
if ($state['running']) {
    $failed('the window did not close');
}
$window = null;
echo (string) file_get_contents("$work/window.out");
$check($state['exitcode'] === 0, 'everything appeared on screen', (string) file_get_contents("$work/window.err"));
$check(glob("$bridgeDir/*.json") === [], 'the closed window left no bridge file');
$check(! str_contains((string) file_get_contents("$work/driver.log"), $info['token']), 'the token is not in the log');

$lost = $command('create_entity', ['name' => 'Nowhere']);
$check($lost['error'] && str_contains($lost['text'], 'no longer running'), 'the first call after closing is not executed', $lost);
$after = $status();
$check(($after['mode'] ?? null) === 'standalone' && $after['projectOpen'] === false, 'standalone again, with nothing stale open', $after);

fclose($pipes[0]);
proc_close($mcp);
echo "live-mcp passed\n";
