<?php

declare(strict_types=1);

namespace Argus\Apm;

/**
 * The pool's runtime, read when metrics are sent: memory (the RSS of the PHP-FPM pool's workers, or of this process),
 * how many workers there are, and OPcache's hit rate and memory: PHP's equivalent of the heap and GC panels.
 */
final class Runtime
{
    private static ?int $cores = null;

    public static function cores(): int
    {
        if (self::$cores !== null) {
            return self::$cores;
        }
        $n = 0;
        if (\is_readable('/proc/cpuinfo')) {
            $n = \preg_match_all('/^processor\s*:/m', (string) @\file_get_contents('/proc/cpuinfo'));
        }
        if ($n < 1 && \function_exists('shell_exec') && \PHP_OS_FAMILY === 'Darwin') {
            $n = (int) @\shell_exec('sysctl -n hw.ncpu');
        }
        return self::$cores = \max(1, $n);
    }

    /** @return array<string, array{string, int|float}> */
    public static function gauges(): array
    {
        $out = [];
        [$rss, $workers] = self::pool();
        $out['process.memory.usage'] = ['By', $rss];
        if ($workers > 0) {
            $out['php.fpm.workers'] = ['{process}', $workers];
        }
        if (\function_exists('opcache_get_status')) {
            $s = @\opcache_get_status(false);
            if (\is_array($s) && !empty($s['opcache_enabled'])) {
                $out['php.opcache.hit_ratio'] = ['1', (float) ($s['opcache_statistics']['opcache_hit_rate'] ?? 0) / 100];
                $out['php.opcache.memory.used'] = ['By', (int) ($s['memory_usage']['used_memory'] ?? 0)];
            }
        }
        return $out;
    }

    /** [RSS bytes, worker count]: the FPM pool (this worker's siblings under the same master) on Linux, else this process. */
    private static function pool(): array
    {
        $self = self::rss('self');
        if (\PHP_SAPI !== 'fpm-fcgi' || !\function_exists('posix_getppid') || !\is_dir('/proc')) {
            return [$self ?? \memory_get_usage(true), 0];
        }
        $master = \posix_getppid();
        $total = 0;
        $n = 0;
        foreach (@\scandir('/proc') ?: [] as $pid) {
            if (!\ctype_digit($pid)) {
                continue;
            }
            $stat = @\file_get_contents("/proc/$pid/stat");
            // pid (comm) state ppid …
            if ($stat === false || !\preg_match('/\) \S (\d+) /', $stat, $m) || (int) $m[1] !== $master) {
                continue;
            }
            $total += self::rss($pid) ?? 0;
            $n++;
        }
        return $n > 0 ? [$total, $n] : [$self ?? \memory_get_usage(true), 0];
    }

    private static function rss(string $pid): ?int
    {
        $s = @\file_get_contents("/proc/$pid/status");
        return ($s !== false && \preg_match('/^VmRSS:\s+(\d+) kB/m', $s, $m)) ? (int) $m[1] * 1024 : null;
    }
}
