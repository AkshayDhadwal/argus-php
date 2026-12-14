<?php

declare(strict_types=1);

namespace Argus\Apm;

/**
 * Where a PHP app's telemetry waits to be sent: a directory shared by every worker of a PHP-FPM pool (and the app's
 * CLI processes), in the system temp directory unless ARGUS_SPOOL_DIR says otherwise.
 *
 * Why: a PHP-FPM request keeps nothing in memory after it ends and can't keep a connection open, so sending from
 * every request would cost each one a TLS handshake. Instead each request appends its spans and log records, encoded
 * (Otlp.php: appended export requests are one export request), and a one-line request summary for the metrics. A
 * worker that finishes a request when a flush is due (every ARGUS_FLUSH_INTERVAL_MS, 5 s; at once after an error)
 * takes the lock, ends its response to the client first (fastcgi_finish_request), and sends everything in one
 * request per signal. The request metrics are aggregated across the pool here, cumulative, as one instance.
 *
 * Bounded: each file has a size cap (errors the largest); past it new data is dropped, errors last. When Argus is
 * unreachable, sending backs off (5 s doubling to 5 min) so the pool's workers don't each wait on it.
 */
final class Spool
{
    private const CAPS = ['traces' => 8 << 20, 'logs' => 8 << 20, 'errors' => 16 << 20, 'requests' => 4 << 20];
    private const PATHS = ['traces' => '/v1/traces', 'logs' => '/v1/logs', 'errors' => '/v1/logs'];
    /** OpenTelemetry's HTTP server duration buckets (seconds). */
    public const BOUNDS = [0.005, 0.01, 0.025, 0.05, 0.075, 0.1, 0.25, 0.5, 0.75, 1, 2.5, 5, 7.5, 10];
    private const MAX_SERIES = 1000;

    public readonly string $dir;
    private ?string $instance = null;

    public function __construct(private readonly Config $c)
    {
        $uid = \function_exists('posix_geteuid') ? \posix_geteuid() : \getmyuid();
        $this->dir = $c->spoolDir !== '' ? \rtrim($c->spoolDir, '/')
            : \sys_get_temp_dir() . '/argus-apm-' . \substr(\sha1("$uid|{$c->endpoint}|{$c->apiKey}|{$c->serviceName}|{$c->environment}"), 0, 16);
        if (!\is_dir($this->dir) && !@\mkdir($this->dir, 0700, true) && !\is_dir($this->dir)) {
            throw new \RuntimeException("cannot create the spool directory {$this->dir}");
        }
    }

    private function path(string $name): string
    {
        return $this->dir . '/' . $name;
    }

    /** The pool's instance: one id while its spool exists (an FPM pool, a host's CLI processes). */
    public function instance(): string
    {
        if ($this->instance !== null) {
            return $this->instance;
        }
        $f = $this->path('instance');
        $id = @\file_get_contents($f);
        if (!\is_string($id) || \strlen($id) !== 36) {
            $b = \random_bytes(16);
            $b[6] = \chr((\ord($b[6]) & 0x0f) | 0x40);
            $b[8] = \chr((\ord($b[8]) & 0x3f) | 0x80);
            $id = \vsprintf('%s%s-%s-%s-%s-%s%s%s', \str_split(\bin2hex($b), 4));
            // First writer wins; a concurrent one reads it back.
            $h = @\fopen($f, 'x');
            if ($h !== false) {
                \fwrite($h, $id);
                \fclose($h);
                @\file_put_contents($this->path('started'), (string) Clock::now());
            } else {
                \usleep(1000);
                $id = (string) @\file_get_contents($f) ?: $id;
            }
        }
        return $this->instance = $id;
    }

    private function append(string $name, string $bytes): void
    {
        if ($bytes === '') {
            return;
        }
        $f = $this->path($name);
        $size = @\filesize($f);
        if ($size !== false && $size + \strlen($bytes) > self::CAPS[$name]) {
            @\file_put_contents($this->path('dropped'), $name[0], \FILE_APPEND);
            return;
        }
        @\file_put_contents($f, $bytes, \FILE_APPEND | \LOCK_EX);
    }

    /** Spools one trace's data (or a CLI process's records outside a trace). */
    public function write(array $data, array $resource, bool $sampled): void
    {
        if ($sampled && $data['spans'] !== []) {
            $this->append('traces', Otlp::traces($resource, $data['spans']));
        }
        $plain = [];
        $errors = [];
        foreach ($data['records'] as $r) {
            if ($r[8]) {
                $errors[] = $r;
            } else {
                $plain[] = $r;
            }
        }
        if ($plain !== []) {
            $this->append('logs', Otlp::logs($resource, $plain));
        }
        if ($errors !== []) {
            $this->append('errors', Otlp::logs($resource, $errors));
        }
        $h = $data['http'];
        if ($h !== null && $data['root'] !== null) {
            $dur = \max(0, ($data['root']->end - $data['root']->start)) / 1e9;
            $line = \json_encode([$h['method'], $h['route'], $h['status'] ?? 0, \round($dur, 6), \round($data['cpu'], 6)]);
            $this->append('requests', $line . "\n");
        }
    }

    public function due(bool $urgent, int $intervalMs): bool
    {
        if ($urgent || $intervalMs === 0) {
            return true;
        }
        $at = @\filemtime($this->path('due'));
        return $at === false || $at <= \time();
    }

    /** Sends what's spooled, in at most $timeoutMs. With $wait, waits (that long at most) for another worker's flush. */
    public function flush(int $timeoutMs, bool $wait = false, bool $force = false): bool
    {
        $deadline = \microtime(true) + $timeoutMs / 1000;
        $lock = @\fopen($this->path('lock'), 'c');
        if ($lock === false) {
            return false;
        }
        try {
            while (!\flock($lock, \LOCK_EX | \LOCK_NB)) {
                if (!$wait || \microtime(true) >= $deadline) {
                    return false;
                }
                \usleep(5000);
            }
            $state = $this->readState();
            $now = \time();
            if (!$force && ($state['backoff_until'] ?? 0) > $now) {
                @\touch($this->path('due'), (int) $state['backoff_until']);
                return false;
            }
            // Requests that ended while this one was sending skipped their flush (the lock was taken): send theirs too.
            $rounds = 0;
            do {
                $ok = $this->send($state, $deadline, $force);
            } while ($ok && ++$rounds < 3 && \microtime(true) < $deadline - 0.2 && $this->pending());
            $next = $ok ? $now + (int) \ceil($this->c->flushIntervalMs / 1000) : (int) $state['backoff_until'];
            @\touch($this->path('due'), \max($next, $now));
            $this->writeState($state);
            return $ok;
        } finally {
            \flock($lock, \LOCK_UN);
            \fclose($lock);
        }
    }

    private function pending(): bool
    {
        foreach (\array_keys(self::PATHS) as $name) {
            if (\is_file($this->path($name))) {
                return true;
            }
        }
        return \is_file($this->path('requests'));
    }

    /** Takes a spool file for sending: the new data joins any left from a failed attempt. */
    private function take(string $name): string
    {
        $f = $this->path($name);
        $sending = $f . '.sending';
        if (\is_file($f)) {
            if (\is_file($sending)) {
                $more = $this->readLocked($f);
                @\unlink($f);
                if (@\filesize($sending) + \strlen($more) <= self::CAPS[$name] * 2) {
                    @\file_put_contents($sending, $more, \FILE_APPEND);
                }
            } else {
                @\rename($f, $sending);
            }
        }
        return \is_file($sending) ? $this->readLocked($sending) : '';
    }

    /** Waits for a request still appending to it (appends hold an exclusive lock). */
    private function readLocked(string $f): string
    {
        $h = @\fopen($f, 'r');
        if ($h === false) {
            return '';
        }
        \flock($h, \LOCK_SH);
        $data = (string) \stream_get_contents($h);
        \flock($h, \LOCK_UN);
        \fclose($h);
        return $data;
    }

    private function send(array &$state, float $deadline, bool $force): bool
    {
        $payloads = [];
        foreach (\array_keys(self::PATHS) as $name) {
            $body = $this->take($name);
            if ($body !== '') {
                $payloads[$name] = $body;
            }
        }
        $this->aggregate($state);
        $nowNs = Clock::now();
        $metricsDue = $force || ($nowNs - ($state['metrics_at'] ?? 0)) / 1e6 >= $this->c->metricsIntervalMs;
        if ($metricsDue && ($state['series'] ?? []) !== []) {
            $payloads['metrics'] = Otlp::metrics(Argus::resource($this), $this->metrics($state, $nowNs), (int) ($state['start'] ?? $nowNs), $nowNs);
        }
        if (($d = @\file_get_contents($this->path('dropped'))) !== false && $d !== '') {
            @\unlink($this->path('dropped'));
            Log::warn('more data than could be sent: some ' . (\str_contains($d, 'e') ? 'errors, ' : '') . 'spans and log records were dropped');
        }
        if ($payloads === []) {
            return true;
        }
        $results = Http::postAll($this->c, $payloads, $deadline);
        $ok = true;
        foreach ($results as $name => [$code, $err]) {
            if ($code >= 200 && $code < 300) {
                if ($name === 'metrics') {
                    $state['metrics_at'] = $nowNs;
                } else {
                    @\unlink($this->path($name) . '.sending');
                }
                continue;
            }
            $ok = false;
            if ($code === 401 || $code === 403) {
                Log::warn("Argus refused the API key (HTTP $code): check ARGUS_API_KEY; nothing is sent until it is fixed");
                if ($name !== 'metrics') {
                    @\unlink($this->path($name) . '.sending');
                }
                $state['failures'] = 6;
            } elseif ($code >= 400 && $code < 500 && $code !== 408 && $code !== 429) {
                Log::warn("Argus rejected a batch (HTTP $code); it is dropped");
                if ($name !== 'metrics') {
                    @\unlink($this->path($name) . '.sending');
                }
            } else {
                Log::warn('could not send to Argus (' . ($err !== '' ? $err : "HTTP $code") . '); retrying with backoff');
            }
        }
        if ($ok) {
            $state['failures'] = 0;
            $state['backoff_until'] = 0;
        } else {
            $state['failures'] = \min(6, ($state['failures'] ?? 0) + 1);
            $state['backoff_until'] = \time() + \min(300, 5 * (2 ** ($state['failures'] - 1)));
        }
        return $ok;
    }

    /** The request summaries since the last flush, into the pool's cumulative series. */
    private function aggregate(array &$state): void
    {
        $f = $this->path('requests');
        if (!\is_file($f)) {
            return;
        }
        $tmp = $f . '.agg';
        @\rename($f, $tmp);
        $lines = \explode("\n", $this->readLocked($tmp));
        @\unlink($tmp);
        $state['start'] ??= Clock::now();
        $series = &$state['series'];
        $series ??= [];
        foreach ($lines as $line) {
            $r = $line === '' ? null : \json_decode($line, true);
            if (!\is_array($r) || \count($r) < 5) {
                continue;
            }
            [$method, $route, $status, $dur, $cpu] = $r;
            $k = "$method|$route|$status";
            if (!isset($series[$k]) && \count($series) >= self::MAX_SERIES) {
                $k = "$method||$status";
                $route = null;
            }
            $s = &$series[$k];
            $s ??= ['m' => $method, 'r' => $route, 's' => $status, 'n' => 0, 'sum' => 0.0, 'min' => $dur, 'max' => $dur,
                'b' => \array_fill(0, \count(self::BOUNDS) + 1, 0)];
            $s['n']++;
            $s['sum'] += $dur;
            $s['min'] = \min($s['min'], $dur);
            $s['max'] = \max($s['max'], $dur);
            $i = 0;
            while ($i < \count(self::BOUNDS) && $dur > self::BOUNDS[$i]) {
                $i++;
            }
            $s['b'][$i]++;
            unset($s);
            $state['cpu'] = ($state['cpu'] ?? 0.0) + (float) $cpu;
        }
    }

    private function metrics(array &$state, int $nowNs): array
    {
        $points = [];
        foreach ($state['series'] as $s) {
            $points[] = [['http.request.method' => $s['m'], 'http.route' => $s['r'], 'http.response.status_code' => (int) $s['s']],
                ['count' => $s['n'], 'sum' => $s['sum'], 'min' => $s['min'], 'max' => $s['max'], 'buckets' => $s['b']]];
        }
        $out = [['name' => 'http.server.request.duration', 'unit' => 's', 'description' => 'Duration of HTTP server requests',
            'type' => 'histogram', 'bounds' => self::BOUNDS, 'points' => $points]];

        // CPU the pool's requests used since the last report, as a share of the host's cores. Not on the first report, and not over
        // an interval too short to mean anything: the CPU of every request so far is summed, but the clock only started when the
        // requests were aggregated, so the quotient is huge and was clamped to 100% (ticket #168, a false CPU warning after every
        // deploy). A report without the number is honest; a report of 100% is not.
        $since = (float) (($nowNs - ($state['metrics_at'] ?? $nowNs)) / 1e9);
        if (isset($state['metrics_at']) && $since >= 1.0) {
            $out[] = ['name' => 'process.cpu.utilization', 'unit' => '1', 'type' => 'gauge',
                'points' => [[[], \min(1.0, (float) ($state['cpu'] ?? 0.0) / $since / Runtime::cores())]]];
        }
        $state['cpu'] = 0.0;
        foreach (Runtime::gauges() as $name => [$unit, $value]) {
            $out[] = ['name' => $name, 'unit' => $unit, 'type' => 'gauge', 'points' => [[[], $value]]];
        }
        $out[] = ['name' => 'process.uptime', 'unit' => 's', 'type' => 'gauge', 'points' => [[[], (int) (($nowNs - ($state['start'] ?? $nowNs)) / 1e9)]]];
        return $out;
    }

    private function readState(): array
    {
        $s = @\file_get_contents($this->path('state.json'));
        $v = \is_string($s) ? \json_decode($s, true) : null;
        return \is_array($v) ? $v : [];
    }

    private function writeState(array $state): void
    {
        $tmp = $this->path('state.json.' . \getmypid());
        if (@\file_put_contents($tmp, \json_encode($state)) !== false) {
            @\rename($tmp, $this->path('state.json'));
        }
    }
}
