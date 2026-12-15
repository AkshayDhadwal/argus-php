<?php

declare(strict_types=1);

namespace Argus\Apm;

/**
 * What the current trace has recorded: its spans and log records. A web request is one trace, from Composer's
 * autoloader to the end of the script; in a long-running worker (Laravel's queue:work) each job is one. Kept in
 * memory until the trace ends, then spooled (Spool.php). Outside a trace (a CLI script), log records and errors are
 * kept without a trace id and sent when the script ends.
 */
final class Recorder
{
    private static ?Span $root = null;
    /** @var list<Span> */
    private static array $stack = [];
    /** @var list<Span> */
    private static array $done = [];
    /** @var list<array> */
    private static array $records = [];
    private static bool $hasError = false;
    private static ?bool $sampled = null;
    private static float $cpuStart = 0.0;
    /** @var array{method: string, route: ?string, status: ?int}|null */
    public static ?array $http = null;
    /** @var array<string, mixed>|null the root's attributes to apply at the end (route known late) */
    private static ?array $late = null;

    private const MAX_RECORDS = 1000;
    private const MAX_SPANS = 2000;

    public static function root(): ?Span
    {
        return self::$root;
    }

    public static function current(): ?Span
    {
        return self::$stack === [] ? self::$root : self::$stack[\count(self::$stack) - 1];
    }

    public static function traceKey(): string
    {
        return self::$root === null ? '-' : \bin2hex(self::$root->traceId);
    }

    /** The incoming traceparent's sampled flag, if the trace continues one. */
    public static function sampledFlag(): ?bool
    {
        return self::$sampled;
    }

    public static function hasError(): bool
    {
        return self::$hasError;
    }

    /** The web request: a SERVER span from the request's start time (before the app booted), continuing an incoming traceparent. */
    public static function beginRequest(): void
    {
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $start = isset($_SERVER['REQUEST_TIME_FLOAT']) ? Clock::fromSeconds((float) $_SERVER['REQUEST_TIME_FLOAT']) : Clock::now();
        $host = (string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '');
        self::beginHttp($method, (string) (\parse_url($uri, \PHP_URL_PATH) ?: '/'),
            (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http', $host,
            isset($_SERVER['SERVER_PROTOCOL']) ? (string) \preg_replace('#^HTTP/#', '', (string) $_SERVER['SERVER_PROTOCOL']) : null,
            (string) ($_SERVER['HTTP_TRACEPARENT'] ?? ''), $start);
    }

    /** A web request as a SERVER span: from PHP's globals (beginRequest), or from the request a long-running worker (Octane) received. */
    public static function beginHttp(string $method, string $path, string $scheme, string $host, ?string $protocol, string $traceparent, ?int $start = null): void
    {
        $s = self::begin($method, Otlp::KIND_SERVER, $traceparent, $start);
        $s->attributes = [
            'http.request.method' => $method,
            'url.path' => $path,
            'url.scheme' => $scheme,
            'server.address' => $host === '' ? null : (string) \preg_replace('/:\d+$/', '', $host),
            'network.protocol.version' => $protocol,
        ];
        self::$http = ['method' => $method, 'route' => null, 'status' => null];
    }

    /** Drops the trace begun when PHP started (a long-running worker's boot is not a request); log records so far are kept. */
    public static function abandon(): void
    {
        self::$root = null;
        self::$stack = [];
        self::$done = [];
        self::$http = null;
        self::$late = null;
        self::$hasError = false;
        Errors::reset();
    }

    /** Starts a trace (a request, a queue job). */
    public static function begin(string $name, int $kind, string $traceparent = '', ?int $start = null): Span
    {
        $trace = \random_bytes(16);
        $parent = '';
        self::$sampled = null;
        if (\preg_match('/^00-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})$/', \strtolower(\trim($traceparent)), $m)
            && $m[1] !== \str_repeat('0', 32) && $m[2] !== \str_repeat('0', 16)) {
            $trace = \hex2bin($m[1]);
            $parent = \hex2bin($m[2]);
            self::$sampled = (\hexdec($m[3]) & 1) === 1;
        }
        self::$root = new Span($name, $kind, $trace, \random_bytes(8), $parent, $start ?? Clock::now());
        self::$root->remoteParent = $parent !== '';
        self::$stack = [];
        self::$hasError = false;
        self::$late = null;
        $ru = \getrusage();
        self::$cpuStart = $ru['ru_utime.tv_sec'] + $ru['ru_utime.tv_usec'] / 1e6 + $ru['ru_stime.tv_sec'] + $ru['ru_stime.tv_usec'] / 1e6;
        return self::$root;
    }

    /** The framework knows the route (and the name) only once it routed: set at the end. */
    public static function route(string $method, ?string $route): void
    {
        if (self::$root === null || self::$root->kind !== Otlp::KIND_SERVER) {
            return;
        }
        if ($route !== null && $route !== '' && !\str_starts_with($route, '/')) {
            $route = '/' . $route;
        }
        self::$http = ['method' => $method, 'route' => $route ?: null, 'status' => self::$http['status'] ?? null];
        self::$late = ['name' => $route ? "$method $route" : $method, 'route' => $route ?: null];
    }

    public static function status(int $code): void
    {
        if (self::$http !== null) {
            self::$http['status'] = $code;
        }
    }

    public static function startSpan(string $name, int $kind = Otlp::KIND_INTERNAL, array $attributes = [], ?int $start = null): ?Span
    {
        $parent = self::current();
        if ($parent === null) {
            return null;
        }
        $s = new Span($name, $kind, $parent->traceId, \random_bytes(8), $parent->spanId, $start ?? Clock::now());
        $s->attributes = $attributes;
        return $s;
    }

    public static function push(Span $s): void
    {
        self::$stack[] = $s;
    }

    public static function pop(Span $s): void
    {
        $i = \array_search($s, self::$stack, true);
        if ($i !== false) {
            \array_splice(self::$stack, $i, 1);
        }
        self::done($s);
    }

    /** A finished span (Laravel's query events arrive with the duration: start = end - duration). */
    public static function done(Span $s): void
    {
        $s->finish();
        if (\count(self::$done) < self::MAX_SPANS) {
            self::$done[] = $s;
        }
    }

    /** @param array<string, mixed> $attrs */
    public static function log(int $severity, string $message, array $attrs, string $category, bool $isError = false): void
    {
        $span = self::current();
        if ($isError) {
            self::$hasError = true;
        }
        self::$records[] = [Clock::now(), $severity, Logs::text($severity), $message, $attrs,
            $span?->traceId ?? '', $span?->spanId ?? '', $category, $isError];
        // A CLI process logging outside any trace: written out in chunks, not held until it exits.
        if (self::$root === null && \count(self::$records) >= self::MAX_RECORDS) {
            Argus::persist(self::take(false));
        }
    }

    /**
     * Ends the trace and hands over what it recorded.
     *
     * @return array{spans: list<Span>, records: list<array>, sampled: ?bool, http: ?array, error: bool, cpu: float, root: ?Span}
     */
    public static function take(bool $endTrace = true, ?int $status = null): array
    {
        $root = $endTrace ? self::$root : null;
        $cpu = 0.0;
        if ($root !== null) {
            if (self::$late !== null && $root->kind === Otlp::KIND_SERVER) {
                $root->name = self::$late['name'];
                $root->attributes['http.route'] = self::$late['route'];
            }
            if ($status !== null && self::$http !== null) {
                self::$http['status'] = $status;
            }
            if (self::$http !== null && self::$http['status'] !== null) {
                $root->attributes['http.response.status_code'] = self::$http['status'];
                if (self::$http['status'] >= 500) {
                    $root->fail();
                }
            }
            foreach (\array_reverse(self::$stack) as $open) {
                self::done($open);
            }
            $root->finish();
            self::$done[] = $root;
            $ru = \getrusage();
            $cpu = \max(0.0, $ru['ru_utime.tv_sec'] + $ru['ru_utime.tv_usec'] / 1e6 + $ru['ru_stime.tv_sec'] + $ru['ru_stime.tv_usec'] / 1e6 - self::$cpuStart);
        }
        $out = ['spans' => $endTrace ? self::$done : [], 'records' => self::$records, 'sampled' => self::$sampled,
            'http' => $root !== null ? self::$http : null, 'error' => self::$hasError, 'cpu' => $cpu, 'root' => $root];
        self::$records = [];
        if ($endTrace) {
            self::$done = [];
            self::$stack = [];
            self::$root = null;
            self::$http = null;
            self::$hasError = false;
            Errors::reset();
        }
        return $out;
    }
}
