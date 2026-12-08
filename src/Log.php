<?php

declare(strict_types=1);

namespace Argus\Apm;

/**
 * Argus's own messages: one "[argus]" line in the PHP error log (stderr for the CLI). PHP-FPM runs each request in
 * a fresh state, so "once" means once per hour across the pool: a marker file per message and app in the temp directory.
 */
final class Log
{
    /** @var array<string, true> */
    private static array $said = [];

    public static function warn(string $message): void
    {
        // Per app (its install directory and spool), so each app on a host says it once.
        $key = \substr(\sha1($message . '|' . __DIR__ . '|' . (Argus::config()?->spoolDir ?? '')), 0, 12);
        if (isset(self::$said[$key])) {
            return;
        }
        self::$said[$key] = true;
        if (\PHP_SAPI !== 'cli') {
            $marker = \sys_get_temp_dir() . '/argus-said-' . $key;
            $at = @\filemtime($marker);
            if ($at !== false && $at > \time() - 3600) {
                return;
            }
            @\touch($marker);
        }
        self::write($message);
    }

    public static function debug(string $message): void
    {
        if (Argus::config()?->debug) {
            self::write($message);
        }
    }

    private static function write(string $message): void
    {
        if (\PHP_SAPI === 'cli' && \defined('STDERR')) {
            @\fwrite(\STDERR, "[argus] $message\n");
        } else {
            @\error_log("[argus] $message");
        }
    }
}
