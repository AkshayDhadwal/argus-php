# onebyphantom/argus-apm

Application monitoring for PHP apps, sent to your Argus workspace. Require the package, give your app its API key:
there is nothing else to configure and no code to change. Laravel and Symfony are picked up by themselves.

## Setup

1. In Argus, open **Applications → Add an application** and create an API key (`obs_key_…`). It is shown once.
2. Add the package to your app (PHP 8.2 or newer, with the `curl` and `zlib` extensions). It has no dependencies:

   ```sh
   composer require onebyphantom/argus-apm
   ```

3. Give your app the key:

   - **Laravel:** `ARGUS_API_KEY=obs_key_...` in `.env` (or your platform's environment: Forge, Vapor, Cloud…).
   - **Symfony:** `ARGUS_API_KEY=obs_key_...` in `.env.local`, or a real environment variable.
   - **PHP-FPM:** `env[ARGUS_API_KEY] = obs_key_...` in the pool configuration, or `clear_env = no` to pass the
     environment on. PHP-FPM gives its workers an empty environment by default.

Within a minute of its first request, your app appears in **Applications**.

That is all. Composer's autoloader starts Argus at the start of every request and script (`autoload.files`), Laravel
discovers its service provider and Symfony Flex registers its bundle (`Argus\Apm\ArgusApmBundle`; without Flex, add it
to `config/bundles.php`). `\Argus\Apm\Argus::status()` says whether it is running, and if not, why.

**Prefer code?** Options can be set early in `public/index.php`, after `vendor/autoload.php`:

```php
\Argus\Apm\Argus::start(['service_name' => 'shop', 'sample_rate' => 0.5]);   // returns Status(started, reason)
```

**Already using OpenTelemetry PHP** (`OTEL_PHP_AUTOLOAD_ENABLED=true`)? Argus does not run a second setup next to
yours. It warns once, `status()` says why, and your setup keeps working; point its OTLP exporter at Argus instead
(endpoint `https://app.onebyphantom.com/otlp`, header `Authorization=Bearer <key>`).

## What you get

| | |
|---|---|
| **Endpoints** | Requests per minute, 5xx rate, p50/p95 latency per route (`GET /orders/{id}`), from Laravel's and Symfony's routers. A plain PHP app's requests are counted by method and status. |
| **Errors** | Exceptions that ended a request with a 5xx, however your app answered it (Laravel's handler, Symfony's error controller, your own); every log record with an exception (Laravel's handler and Symfony's error listener log what they report); uncaught exceptions and PHP fatal errors, out of memory and time limit included (read when the script ends: PHP's own output, logging and exit code are unchanged); console command errors; failed queue jobs and Messenger messages; `Argus::captureException`. An HTTP exception your app turned into a 404 or 403 is not an error. Grouped by type and message, each with its stack trace and a link to the request it happened in, and reported once even when it is also logged. |
| **Traces** | Each request, with its database queries (Laravel's query builder and Eloquent; Doctrine DBAL 4 and ORM in Symfony) and outgoing calls through Laravel's `Http` client (which pass the trace on in `traceparent`). An incoming `traceparent` is continued. Your own steps: `Argus::span()`. |
| **Jobs** | Laravel queue jobs (`queue:work`, Horizon) and Symfony Messenger messages: one trace each, failed ones with their error; a Laravel job queued in a request continues that request's trace. Jobs run synchronously are spans of the request. |
| **Dependencies** | Calls per database and service, their failure rate and p95. |
| **Runtime** | CPU used by requests, memory of the PHP-FPM pool (RSS of its workers), worker count, OPcache hit ratio and memory. |
| **Logs** | Your Laravel log records and Monolog records at INFO and above (`ARGUS_LOG_LEVEL`), linked to the request that wrote them; Symfony's own channels (request, doctrine, deprecation…) at WARNING and above. Your logging setup is unchanged. Without a framework: `Argus::log()`. |
| **Deploys** | Each new version (your CI's commit SHA, or the reference Composer installed your project at) is recorded as a deploy; when errors or latency rise right after, incidents name it as the likely cause. |
| **Alerts** | The built-in rule *Application errors and latency* watches every application: more than 5% failed requests, or p95 over 2 s. |

## How PHP is different

PHP-FPM runs each request in a fresh process state and keeps nothing running between requests, so Argus has no
background thread. Each request appends what it recorded to a spool in the temporary directory, shared by the pool
(`sys_get_temp_dir()/argus-apm-…`, or `ARGUS_SPOOL_DIR`); after the response is sent (`fastcgi_finish_request`), the
request that finds the spool due sends it all in one batch: every 5 s (`ARGUS_FLUSH_INTERVAL_MS`), at once after an
error. Request metrics are added up across the pool, which reports as one instance.

- **An idle site sends nothing until its next request.** Metrics and logs of the last requests before a quiet spell
  wait for the next one; errors are sent right away. The *Instances* count shows pools that served a request in the
  last minutes.
- **Apache with mod_php** has no `fastcgi_finish_request`: the batch is sent before the connection closes, which adds
  the send time (a few milliseconds) to one request every 5 s. PHP-FPM (behind nginx, Apache or Caddy) and
  FrankenPHP's classic mode don't have this.
- **Laravel Octane** (FrankenPHP, Swoole, RoadRunner) keeps the app in memory between requests: each request is a trace of
  its own, sent when it has been answered (at once after an error, otherwise every `ARGUS_FLUSH_INTERVAL_MS`, 5 s; set it to
  0 to send after every request), and the worker's last data is sent when it stops. Tested with FrankenPHP. Other worker
  modes (plain FrankenPHP worker scripts, RoadRunner without Octane) are not covered yet: logs and errors there wait for the
  process to end.
- **CLI scripts and commands** send what they recorded when they end (2 s at most); `queue:work` and
  `messenger:consume` send after each job.
- **Serverless (Bref on AWS Lambda):** detected; everything is sent before each invocation returns. Not tested on
  Lambda yet.

## Configuration

Everything is optional except the key. Options passed to `start()` win over the environment. Variables in `.env`
files work (Laravel's and Symfony's loaders put them in `$_ENV`/`$_SERVER`; Argus reads them when the request ends).

| Environment | `start()` option | Default |
|---|---|---|
| `ARGUS_API_KEY` | `api_key` | — (required) |
| `ARGUS_SERVICE_NAME` (or `OTEL_SERVICE_NAME`) | `service_name` | your `composer.json` name (`acme/shop` → `shop`), or the project folder's name for a framework skeleton's (`laravel/laravel`) |
| `ARGUS_SERVICE_VERSION` | `service_version` | a commit SHA from your CI or host (`GITHUB_SHA`, `GIT_COMMIT`, `CI_COMMIT_SHA`, `SOURCE_VERSION`, `RENDER_GIT_COMMIT`, `HEROKU_SLUG_COMMIT`, `K_REVISION`, …), else the reference or version Composer installed your project at |
| `ARGUS_ENVIRONMENT` | `environment` | `APP_ENV`, `DEPLOYMENT_ENVIRONMENT`, `ENVIRONMENT` or `ENV`, lowercased, else `production` |
| `ARGUS_SAMPLE_RATE` | `sample_rate` | `1` (trace every request; metrics count every request, errors are always reported) |
| `ARGUS_CAPTURE_LOGS` | `capture_logs` | `true` |
| `ARGUS_LOG_LEVEL` | `log_level` | `info` |
| `ARGUS_CAPTURE_ERRORS` | `capture_errors` | `true` |
| `ARGUS_FLUSH_INTERVAL_MS` | `flush_interval_ms` | `5000` |
| `ARGUS_METRICS_INTERVAL_MS` | `metrics_interval_ms` | `30000` (minimum 5000) |
| `ARGUS_SPOOL_DIR` | `spool_dir` | a directory of its own in `sys_get_temp_dir()` |
| `ARGUS_ENDPOINT` | `endpoint` | `https://app.onebyphantom.com/otlp`; set it for a self-hosted Argus |
| `ARGUS_DISABLED=true` | `disabled` | off |
| `ARGUS_DEBUG=true` | `debug` | off |

`resource_attributes` adds attributes to everything sent; `OTEL_RESOURCE_ATTRIBUTES` works too.

## API

```php
use Argus\Apm\Argus;

Argus::start($options);                           // never throws; returns Status(started, reason)
Argus::status();                                  // the same, at any time
Argus::captureException($e, ['order.id' => 42]);  // a handled exception
Argus::log('warning', 'low stock for {sku}', ['sku' => 'A-1']);   // without Laravel's or Symfony's logger
$total = Argus::span('price cart', fn ($span) => $cart->price(), ['items' => 3]);   // a step of your own
Argus::flush(5.0);                                // send now (a long script, a test)
```

## Safety

- **It never breaks your app.** A missing or malformed key, an unreachable Argus, an unwritable temp directory or a
  failed send writes one `[argus]` line to PHP's error log (stderr for the CLI), once an hour, and your app runs as
  before. Nothing Argus does throws into your code.
- **A slow or down Argus doesn't slow your responses.** Data is sent after the response, at most 2 s per attempt,
  by one worker at a time (the others don't wait); after a failure Argus backs off (5 s, doubling to 5 min). Tested
  with an Argus that never answers: responses kept their speed.
- **Errors are kept when it is overloaded.** The spool has a cap per kind (spans and logs 8 MB, errors 16 MB, so
  errors outlast the rest); tested with 300 errors and 5,000 log lines in one request: all 300 arrived.
- **Its memory stays flat.** A request keeps at most 2,000 spans and 1,000 log records outside a trace; request
  metrics are kept for at most 1,000 route/status series.
- **Credentials are not collected.** Request and response bodies, headers, cookies and query strings are not
  recorded; SQL is recorded without its bound values; Argus masks passwords, tokens and keys in URLs, SQL, log lines
  and exception messages before storing them.
- **Its cost.** About 0.25 ms per request on a bare PHP script (0.85 → 1.1 ms); within noise on Laravel (16 ms) and
  Symfony (6 ms) routes with a query. No process, extension or daemon to install.
- **Your key only writes.** It can send data to its workspace and nothing else; revoke it in Argus at any time.
  Keep it in your secrets, not in git.

## How it works

`onebyphantom/argus-apm` records spans and log records itself and sends them as OTLP/HTTP (protobuf, gzip) to Argus with your key:
the same data and semantic conventions as Argus's OpenTelemetry-based SDKs for other languages. It is not the
OpenTelemetry PHP SDK: that needs the `opentelemetry` C extension for automatic instrumentation, and exports from the
request itself unless a collector runs next to PHP-FPM, which is the setup this package avoids.

## Develop

```sh
tests/run-tests.sh -q     # creates Laravel and Symfony apps from their skeletons (first run), installs this
                          # package into them, runs them under PHP-FPM and nginx against a fake Argus
```

The tests need PHP 8.2+ with php-fpm and Composer, nginx, and Python 3 with `pytest` and `opentelemetry-proto`. What
earlier SDKs got wrong, the contract each one must meet, and how this one was checked:
[testing/sdk-node-findings.md](../../../testing/sdk-node-findings.md).
