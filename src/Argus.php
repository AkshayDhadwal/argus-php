<?php

declare(strict_types=1);

namespace Argus\Apm;

/**
 * Argus application monitoring for PHP. With the package installed, it starts by itself: Composer's autoloader runs
 * src/register.php, which begins recording the request, and the framework integrations (Laravel's service
 * provider, Symfony's bundle) name it by route and report errors, logs, queries and HTTP calls. The methods here are
 * for configuring Argus in code, reporting handled exceptions, custom spans and flushing in scripts.
 */
final class Argus
{
    public const VERSION = '0.1.4';
    /** The longest Argus delays the end of a script or the worker after a request: 2 s, even when Argus hangs. */
    public const EXIT_FLUSH_MS = 2000;

    private static bool $started = false;
    /** A worker serving many requests (Laravel Octane): each request is sent when it ends; the response is not "finished" early. */
    private static bool $worker = false;
    /** Freed when the script ends, so Argus can record a fatal "Allowed memory size exhausted" error. */
    private static ?string $reserve = null;
    /** @var array<string, mixed> */
    private static array $options = [];
    private static ?Config $config = null;
    private static ?Spool $spool = null;
    /** @var array<string, mixed>|null */
    private static ?array $resource = null;

    /** Called by Composer's autoloader (src/register.php). */
    public static function autoStart(): void
    {
        if (self::$started) {
            return;
        }
        self::$started = true;
        self::$reserve = \str_repeat(' ', 64 * 1024);
        try {
            if (\PHP_SAPI !== 'cli' && \PHP_SAPI !== 'phpdbg') {
                Recorder::beginRequest();
            }
            \register_shutdown_function([self::class, 'onShutdown']);
        } catch (\Throwable) {
            // Never stop the app from starting.
        }
    }

    /**
     * Configures Argus in code (options win over the environment): api_key, service_name, service_version,
     * environment, endpoint, sample_rate, capture_logs, capture_errors, log_level, metrics_interval_ms,
     * flush_interval_ms, spool_dir, resource_attributes, disabled, debug. Never throws.
     *
     * @param array<string, mixed> $options
     */
    public static function start(array $options = []): Status
    {
        self::$options = $options + self::$options;
        self::$config = null;
        self::$spool = null;
        self::$resource = null;
        self::autoStart();
        return self::status();
    }

    /** Whether Argus is monitoring this app, and if not, why. */
    public static function status(): Status
    {
        try {
            $c = self::config();
            if ($c === null || $c->disabled) {
                return new Status(false, 'disabled (ARGUS_DISABLED)');
            }
            if (($why = $c->problem()) !== null) {
                return new Status(false, $why);
            }
            if (($why = self::otherSetup()) !== null) {
                return new Status(false, $why);
            }
            return new Status(true, null);
        } catch (\Throwable $e) {
            return new Status(false, 'could not start: ' . $e->getMessage());
        }
    }

    public static function config(): ?Config
    {
        return self::$config ??= Config::from(self::$options);
    }

    /**
     * Reports an exception the app handled, linked to the current request's trace. Each error is reported once.
     *
     * @param array<string, mixed> $attributes
     */
    public static function captureException(\Throwable $exception, array $attributes = []): void
    {
        try {
            Errors::capture($exception, false, $attributes);
        } catch (\Throwable) {
        }
    }

    /**
     * Runs $fn inside a span of its own (a child of the current request's): a slow step, a call Argus doesn't trace.
     * An exception $fn throws marks the span failed and is rethrown.
     *
     * @template T
     * @param callable(?Span): T $fn
     * @param array<string, mixed> $attributes
     * @return T
     */
    public static function span(string $name, callable $fn, array $attributes = []): mixed
    {
        $s = Recorder::startSpan($name, Otlp::KIND_INTERNAL, $attributes);
        if ($s === null) {
            return $fn(null);
        }
        Recorder::push($s);
        try {
            return $fn($s);
        } catch (\Throwable $e) {
            $s->addException($e);
            $s->fail(Errors::message($e));
            throw $e;
        } finally {
            Recorder::pop($s);
        }
    }

    /**
     * Sends a log record (PSR-3 levels: debug … emergency), for apps without Laravel's or Symfony's logger. An
     * exception in $context['exception'] at error level or above is reported as an error.
     *
     * @param array<string, mixed> $context
     */
    public static function log(string $level, string|\Stringable $message, array $context = []): void
    {
        try {
            Logs::record($level, $message, $context, 'app');
        } catch (\Throwable) {
        }
    }

    /** Sends what's buffered now (a script before it exits by other means, a test). False if not all of it was sent in time. */
    public static function flush(float $timeoutSeconds = 5.0): bool
    {
        try {
            self::persist(Recorder::take(false));
            return self::spool()?->flush((int) ($timeoutSeconds * 1000), wait: true, force: true) ?? false;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @internal Runs at shutdown; registers the step that runs after every other shutdown function. */
    public static function onShutdown(): void
    {
        \register_shutdown_function([self::class, 'finish']);
    }

    /** @internal The script has ended: the fatal error it died of, if any; the request span; spool; maybe send. */
    public static function finish(): void
    {
        self::$reserve = null;
        self::makeRoomAfterMemoryExhaustion();
        try {
            $fatal = Errors::fromShutdown(\error_get_last());
            $status = null;
            if (\PHP_SAPI !== 'cli' && \PHP_SAPI !== 'phpdbg') {
                $code = \http_response_code();
                $status = $fatal !== null ? 500 : (\is_int($code) ? $code : 200);
            }
            self::persist(Recorder::take(Recorder::root() !== null, $status), final: true);
        } catch (\Throwable $e) {
            Log::debug('could not finish: ' . $e->getMessage());
        }
    }

    /**
     * A script that died of "Allowed memory size exhausted" still holds what it allocated while the shutdown functions run, so
     * the 64 KB reserve is not enough to encode and send what Argus recorded: Argus itself ran out of memory there, printed a
     * second fatal error and lost the first (#163). The limit is raised by 64 MB for this last step; PHP's own error output and
     * the exit code are unchanged.
     */
    private static function makeRoomAfterMemoryExhaustion(): void
    {
        try {
            $last = \error_get_last();
            if ($last === null || !($last['type'] & \E_ERROR) || !\str_starts_with($last['message'], 'Allowed memory size')) {
                return;
            }
            $limit = \trim((string) \ini_get('memory_limit'));
            if ($limit === '' || $limit === '-1') {
                return;
            }
            $bytes = (int) $limit * match (\strtolower(\substr($limit, -1))) {
                'g' => 1 << 30,
                'm' => 1 << 20,
                'k' => 1 << 10,
                default => 1,
            };
            @\ini_set('memory_limit', (string) ($bytes + 64 * 1024 * 1024));
        } catch (\Throwable) {
            // best effort
        }
    }

    /** @internal The process serves many requests (Laravel Octane). */
    public static function worker(): void
    {
        self::$worker = true;
    }

    /** @internal A Laravel queue job, or another unit of work in a long-running process, has ended. */
    public static function endTrace(): void
    {
        try {
            self::persist(Recorder::take(true));
        } catch (\Throwable $e) {
            Log::debug('could not end a trace: ' . $e->getMessage());
        }
    }

    /** @internal */
    public static function persist(array $data, bool $final = false): void
    {
        if ($data['records'] === [] && $data['spans'] === [] && $data['http'] === null && !$final) {
            return;
        }
        $c = self::config();
        if ($c === null || $c->disabled) {
            return;
        }
        if (($why = $c->problem() ?? self::otherSetup()) !== null) {
            if ($data['records'] !== [] || $data['spans'] !== []) {
                Log::warn("monitoring is off: $why");
            }
            return;
        }
        $spool = self::spool();
        if ($spool === null) {
            return;
        }
        $spool->write($data, self::resource($spool), self::sampled($data, $c));
        $cli = \PHP_SAPI === 'cli' || \PHP_SAPI === 'phpdbg';
        if ($final && $cli) {
            $spool->flush(self::EXIT_FLUSH_MS, wait: true, force: true);
        } elseif ($spool->due($data['error'] || self::serverless(), $c->flushIntervalMs)) {
            // Not on Lambda: the response ends the invocation there, and the process is frozen until the next one.
            if (!$cli && !self::serverless() && !self::$worker) {
                self::finishResponse();
            }
            $spool->flush(self::EXIT_FLUSH_MS, wait: self::serverless(), force: self::serverless());
        }
    }

    private static function sampled(array $data, Config $c): bool
    {
        return $data['sampled'] ?? self::ratio($data['root'], $c);
    }

    /** @internal Whether the current trace is sent: for the traceparent of outgoing calls. */
    public static function traceSampled(): bool
    {
        return Recorder::sampledFlag() ?? self::ratio(Recorder::root(), self::config());
    }

    private static function ratio(?Span $root, ?Config $c): bool
    {
        $rate = $c?->sampleRate ?? 1.0;
        if ($rate >= 1.0) {
            return true;
        }
        if ($root === null) {
            return $rate > 0;
        }
        // Trace-id ratio, like OpenTelemetry's: the same trace is sampled or not everywhere.
        $v = \unpack('J', "\0" . \substr($root->traceId, 9, 7))[1];
        return $v < $rate * (2 ** 56);
    }

    /** Serverless (Bref on AWS Lambda): the process is frozen after the response, so everything is sent before it. */
    private static function serverless(): bool
    {
        return isset($_SERVER['LAMBDA_TASK_ROOT']) || \getenv('AWS_LAMBDA_FUNCTION_NAME') !== false;
    }

    /** The client has its response before Argus sends anything (PHP-FPM, LiteSpeed). */
    private static function finishResponse(): void
    {
        if (\function_exists('fastcgi_finish_request')) {
            @\fastcgi_finish_request();
        } elseif (\function_exists('litespeed_finish_request')) {
            @\litespeed_finish_request();
        }
    }

    private static function spool(): ?Spool
    {
        if (self::$spool === null) {
            $c = self::config();
            if ($c === null) {
                return null;
            }
            try {
                self::$spool = new Spool($c);
            } catch (\Throwable $e) {
                Log::warn('monitoring is off: ' . $e->getMessage() . ' (set ARGUS_SPOOL_DIR to a writable directory)');
                return null;
            }
        }
        return self::$spool;
    }

    /** OpenTelemetry PHP's own SDK autoloading is on: one setup per process, so Argus stands aside. */
    private static function otherSetup(): ?string
    {
        $v = Config::env('OTEL_PHP_AUTOLOAD_ENABLED');
        if ($v !== null && \in_array(\strtolower($v), ['1', 'true', 'on', 'yes'], true)) {
            return 'OpenTelemetry PHP is set up in this app (OTEL_PHP_AUTOLOAD_ENABLED); Argus does not run a second '
                . 'setup next to it. Point its OTLP exporter at Argus instead';
        }
        return null;
    }

    /** @internal @return array<string, mixed> */
    public static function resource(Spool $spool): array
    {
        if (self::$resource !== null) {
            return self::$resource;
        }
        $c = self::config();
        return self::$resource = \array_filter([
            'service.name' => $c->serviceName,
            'service.version' => $c->serviceVersion !== '' ? $c->serviceVersion : null,
            'service.instance.id' => $spool->instance(),
            'deployment.environment.name' => $c->environment,
            'telemetry.sdk.language' => 'php',
            'telemetry.sdk.name' => 'argus',
            'telemetry.sdk.version' => self::VERSION,
            'telemetry.distro.name' => 'argus-php',
            'telemetry.distro.version' => self::VERSION,
            'process.runtime.name' => 'php',
            'process.runtime.version' => \PHP_VERSION,
            'process.runtime.description' => 'PHP ' . \PHP_VERSION . ' ' . \PHP_SAPI,
            'host.name' => \gethostname() ?: null,
            'os.type' => \strtolower(\PHP_OS_FAMILY) === 'darwin' ? 'darwin' : \strtolower(\PHP_OS_FAMILY),
        ], fn ($v) => $v !== null) + $c->resourceAttributes;
    }
}
