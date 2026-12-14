<?php

declare(strict_types=1);

namespace Argus\Apm\Laravel;

use Argus\Apm\Argus;
use Argus\Apm\Clock;
use Argus\Apm\Db;
use Argus\Apm\Errors;
use Argus\Apm\Logs;
use Argus\Apm\Otlp;
use Argus\Apm\Recorder;
use Argus\Apm\Span;
use Illuminate\Support\ServiceProvider;

/**
 * Laravel, registered by package discovery: names each request by its route, reports the exceptions Laravel's
 * handler reports and those that ended a request with a 5xx, and records logs, database queries, outgoing HTTP calls
 * (the Http client) and queue jobs (one trace each in queue:work). Everything here listens to Laravel's own events;
 * nothing in the app's code or configuration changes.
 */
final class ArgusServiceProvider extends ServiceProvider
{
    /** @var list<Span> jobs run inside a trace (the sync queue): spans, not traces */
    private static array $jobs = [];

    public function boot(): void
    {
        try {
            $this->listen();
        } catch (\Throwable $e) {
            \Argus\Apm\Log::debug('Laravel integration off: ' . $e->getMessage());
        }
    }

    private function listen(): void
    {
        $events = $this->app['events'];
        if (isset($_SERVER['LARAVEL_OCTANE']) || isset($_ENV['LARAVEL_OCTANE'])) {
            \Argus\Apm\Log::warn('Laravel Octane is not supported yet: its requests are not traced or counted; logs, errors and '
                . 'queue jobs are sent. Run the app under PHP-FPM for request monitoring');
        }

        $events->listen('Illuminate\Foundation\Http\Events\RequestHandled', static function ($e): void {
            $route = $e->request->route();
            $uri = \is_object($route) && \method_exists($route, 'uri') ? $route->uri() : null;
            Recorder::route($e->request->getMethod(), $uri);
            $status = $e->response->getStatusCode();
            Recorder::status($status);
            // The exception Laravel rendered into this response (also when the app's handler doesn't report it).
            $ex = \property_exists($e->response, 'exception') ? $e->response->exception : null;
            if ($status >= 500 && $ex instanceof \Throwable) {
                Errors::capture($ex);
            }
        });

        $events->listen('Illuminate\Log\Events\MessageLogged', static function ($e): void {
            Logs::record($e->level, (string) $e->message, \is_array($e->context) ? $e->context : [], 'laravel');
        });

        $events->listen('Illuminate\Database\Events\QueryExecuted', static function ($e): void {
            $c = $e->connection;
            $h = $c->getConfig('host');
            $end = Clock::now();
            Db::span((string) $e->sql, Db::system((string) $c->getDriverName()), (string) $c->getDatabaseName(),
                \is_array($h) ? (string) ($h[0] ?? '') : (\is_string($h) ? $h : null), $end - (int) ((float) $e->time * 1e6), $end);
        });

        if (\class_exists('Illuminate\Support\Facades\Http') && \method_exists('Illuminate\Http\Client\Factory', 'globalMiddleware')) {
            \Illuminate\Support\Facades\Http::globalMiddleware(self::httpMiddleware(...));
        }

        $events->listen('Illuminate\Queue\Events\JobProcessing', static function ($e): void {
            self::endFailedJob();
            $name = (string) $e->job->resolveName();
            $attrs = [
                'messaging.system' => (string) $e->connectionName,
                'messaging.destination.name' => (string) $e->job->getQueue(),
                'messaging.operation.type' => 'process',
                'messaging.message.id' => (string) $e->job->getJobId(),
            ];
            if (Recorder::root() !== null) {
                $s = Recorder::startSpan("process $name", Otlp::KIND_CONSUMER, $attrs);
                if ($s !== null) {
                    Recorder::push($s);
                    self::$jobs[] = $s;
                }
                return;
            }
            $payload = \method_exists($e->job, 'payload') ? $e->job->payload() : [];
            $root = Recorder::begin("process $name", Otlp::KIND_CONSUMER, (string) ($payload['argus_traceparent'] ?? ''));
            $root->attributes = $attrs;
        });
        $events->listen('Illuminate\Queue\Events\JobProcessed', static fn () => self::endJob(null));
        $events->listen('Illuminate\Queue\Events\JobExceptionOccurred', static fn ($e) => self::endJob($e->exception));
        // A failed job's trace stays open until the worker moves on: Laravel reports the exception after this event.
        $events->listen('Illuminate\Queue\Events\Looping', static fn () => self::endFailedJob());
        $events->listen('Illuminate\Queue\Events\WorkerStopping', static fn () => self::endFailedJob());

        // A job queued in a request continues the request's trace when a worker runs it.
        if (\method_exists($q = $this->app['queue'], 'createPayloadUsing')) {
            $q::createPayloadUsing(static function () {
                $cur = Recorder::current();
                return $cur === null ? [] : ['argus_traceparent' => $cur->traceparent(Argus::traceSampled())];
            });
        }
    }

    private static bool $failedOpen = false;

    private static function endFailedJob(): void
    {
        if (self::$failedOpen) {
            self::$failedOpen = false;
            if (Recorder::root() !== null) {
                Argus::endTrace();
            }
        }
    }

    private static function endJob(?\Throwable $failed): void
    {
        $span = \array_pop(self::$jobs);
        $target = $span ?? Recorder::root();
        if ($failed !== null) {
            Errors::capture($failed);
            $target?->fail(\Argus\Apm\Errors::message($failed));
        }
        if ($span !== null) {
            Recorder::pop($span);
        } elseif ($failed !== null) {
            self::$failedOpen = true;
        } elseif (Recorder::root() !== null) {
            Argus::endTrace();
        }
    }

    /** Guzzle middleware for Laravel's Http client: a CLIENT span per call, the trace passed on in traceparent. */
    private static function httpMiddleware(callable $handler): callable
    {
        return static function ($request, array $options) use ($handler) {
            $uri = $request->getUri();
            $method = $request->getMethod();
            $s = Recorder::startSpan($method, Otlp::KIND_CLIENT, [
                'http.request.method' => $method,
                'server.address' => $uri->getHost(),
                'server.port' => $uri->getPort(),
                'url.full' => (string) $uri->withUserInfo('')->withQuery('')->withFragment(''),
            ]);
            if ($s === null) {
                return $handler($request, $options);
            }
            $request = $request->withHeader('traceparent', $s->traceparent(Argus::traceSampled()));
            return $handler($request, $options)->then(
                static function ($response) use ($s) {
                    $code = $response->getStatusCode();
                    $s->setAttribute('http.response.status_code', $code);
                    if ($code >= 500) {
                        $s->fail();
                    }
                    Recorder::done($s);
                    return $response;
                },
                static function ($reason) use ($s) {
                    $s->setAttribute('error.type', \is_object($reason) ? $reason::class : 'error');
                    $s->fail($reason instanceof \Throwable ? \Argus\Apm\Errors::message($reason) : '');
                    Recorder::done($s);
                    return \GuzzleHttp\Promise\Create::rejectionFor($reason);
                },
            );
        };
    }
}
