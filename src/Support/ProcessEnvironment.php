<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Support;

/**
 * The environment the editor's helper processes inherit.
 *
 * A web server started with `php artisan serve` passes only a few variables on
 * to PHP. Without SystemRoot a Windows child process cannot initialise curl or
 * sockets, and without TEMP the temp directory is the Windows folder.
 */
final class ProcessEnvironment
{
    /** Variables `artisan serve` has to hand through. */
    public const PASSTHROUGH = ['SystemRoot', 'SystemDrive', 'windir', 'ComSpec', 'TEMP', 'TMP', 'USERPROFILE', 'APPDATA', 'LOCALAPPDATA', 'HOME'];

    /** Set what is missing; child processes inherit it. */
    public static function ensure(string $tempDir): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return;
        }

        $root = getenv('SystemRoot') ?: getenv('windir') ?: 'C:\\Windows';
        foreach (['SystemRoot' => $root, 'windir' => $root, 'ComSpec' => $root.'\\System32\\cmd.exe'] as $name => $value) {
            if (! getenv($name)) {
                putenv("{$name}={$value}");
            }
        }

        if (! getenv('TEMP') && ! getenv('TMP') && (is_dir($tempDir) || @mkdir($tempDir, 0777, true))) {
            putenv("TEMP={$tempDir}");
            putenv("TMP={$tempDir}");
        }

        // Symfony Process hands a child only the variables that are also in
        // $_SERVER, which in a web request holds few of them.
        foreach ([...self::PASSTHROUGH, 'PATH', 'PATHEXT'] as $name) {
            $value = getenv($name);
            if ($value !== false) {
                $_SERVER[$name] ??= $value;
            }
        }
    }
}
