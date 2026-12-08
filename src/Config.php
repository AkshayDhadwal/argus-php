<?php

declare(strict_types=1);

namespace Argus\Apm;

/**
 * Settings, from Argus::start() options, else the environment. Read when the request ends, after the app loaded its
 * .env (Laravel and Symfony load it after Composer's autoloader, where Argus starts).
 */
final class Config
{
    public const DEFAULT_ENDPOINT = 'https://app.onebyphantom.com/otlp';
    private const KEY = '/^obs_key_[A-Za-z0-9_-]{20,128}$/';

    public string $apiKey = '';
    public string $endpoint = self::DEFAULT_ENDPOINT;
    public string $serviceName = '';
    public string $serviceVersion = '';
    public string $environment = 'production';
    public float $sampleRate = 1.0;
    public bool $captureLogs = true;
    public bool $captureErrors = true;
    public int $logLevel = 9; // Information
    public int $metricsIntervalMs = 30000;
    public int $flushIntervalMs = 5000;
    public bool $disabled = false;
    public bool $debug = false;
    public string $spoolDir = '';
    /** @var array<string, string> */
    public array $resourceAttributes = [];

    public static function env(string $name): ?string
    {
        // Laravel's and Symfony's Dotenv write .env values to $_ENV and $_SERVER (not always to getenv()).
        $v = $_ENV[$name] ?? $_SERVER[$name] ?? \getenv($name);
        if (!\is_string($v)) {
            return null;
        }
        $v = \trim($v);
        return $v === '' ? null : $v;
    }

    private static function bool(?string $v, bool $default): bool
    {
        return $v === null ? $default : \in_array(\strtolower($v), ['1', 'true', 'yes', 'on'], true);
    }

    /** @param array<string, mixed> $o */
    public static function from(array $o): self
    {
        $c = new self();
        $c->disabled = (bool) ($o['disabled'] ?? self::bool(self::env('ARGUS_DISABLED'), false));
        $c->debug = (bool) ($o['debug'] ?? self::bool(self::env('ARGUS_DEBUG'), false));
        $c->apiKey = \trim((string) ($o['api_key'] ?? self::env('ARGUS_API_KEY') ?? ''));
        $c->endpoint = \rtrim(\trim((string) ($o['endpoint'] ?? self::env('ARGUS_ENDPOINT') ?? self::DEFAULT_ENDPOINT)), '/');
        $c->serviceName = self::cleanName((string) ($o['service_name'] ?? self::env('ARGUS_SERVICE_NAME') ?? self::env('OTEL_SERVICE_NAME') ?? self::defaultName()));
        $c->serviceVersion = (string) ($o['service_version'] ?? self::defaultVersion());
        $c->environment = \strtolower((string) ($o['environment'] ?? self::env('ARGUS_ENVIRONMENT') ?? self::env('APP_ENV')
            ?? self::env('DEPLOYMENT_ENVIRONMENT') ?? self::env('ENVIRONMENT') ?? self::env('ENV') ?? 'production'));
        $rate = $o['sample_rate'] ?? self::env('ARGUS_SAMPLE_RATE');
        $c->sampleRate = \is_numeric($rate) ? \max(0.0, \min(1.0, (float) $rate)) : 1.0;
        $c->captureLogs = (bool) ($o['capture_logs'] ?? self::bool(self::env('ARGUS_CAPTURE_LOGS'), true));
        $c->captureErrors = (bool) ($o['capture_errors'] ?? self::bool(self::env('ARGUS_CAPTURE_ERRORS'), true));
        $c->logLevel = Logs::severity((string) ($o['log_level'] ?? self::env('ARGUS_LOG_LEVEL') ?? 'info'));
        $ms = $o['metrics_interval_ms'] ?? self::env('ARGUS_METRICS_INTERVAL_MS');
        $c->metricsIntervalMs = \max(5000, \is_numeric($ms) ? (int) $ms : 30000);
        $ms = $o['flush_interval_ms'] ?? self::env('ARGUS_FLUSH_INTERVAL_MS');
        $c->flushIntervalMs = \max(0, \is_numeric($ms) ? (int) $ms : 5000);
        $c->spoolDir = (string) ($o['spool_dir'] ?? self::env('ARGUS_SPOOL_DIR') ?? '');
        // OTEL_RESOURCE_ATTRIBUTES ("team=payments,region=eu"), then the option.
        $attrs = [];
        foreach (\explode(',', (string) self::env('OTEL_RESOURCE_ATTRIBUTES')) as $pair) {
            if (\str_contains($pair, '=')) {
                [$k, $v] = \explode('=', $pair, 2);
                if (\trim($k) !== '') {
                    $attrs[\trim(\rawurldecode($k))] = \trim(\rawurldecode($v));
                }
            }
        }
        $c->resourceAttributes = \array_map('strval', (array) ($o['resource_attributes'] ?? [])) + $attrs;
        return $c;
    }

    public function problem(): ?string
    {
        if ($this->apiKey === '') {
            return 'ARGUS_API_KEY is not set (create a key in Argus: Applications, Add an application)';
        }
        if (!\preg_match(self::KEY, $this->apiKey)) {
            return 'ARGUS_API_KEY is not an Argus API key (it starts with obs_key_)';
        }
        if (!\preg_match('#^https?://#i', $this->endpoint)) {
            return "ARGUS_ENDPOINT is not an http(s) URL: {$this->endpoint}";
        }
        if (!\function_exists('curl_init')) {
            return 'the curl extension is not loaded (ext-curl)';
        }
        return null;
    }

    private static function cleanName(string $n): string
    {
        $n = \trim(\preg_replace('/[^A-Za-z0-9._\/-]+/', '-', $n) ?? '', '-');
        return $n === '' ? 'php-app' : \substr($n, 0, 100);
    }

    /** The app's composer.json name (the part after the vendor), unless it's a framework skeleton's; else its folder. */
    private static function defaultName(): string
    {
        $root = self::rootPackage();
        $name = (string) ($root['name'] ?? '');
        if ($name !== '' && !\in_array($name, ['laravel/laravel', 'symfony/skeleton', 'symfony/website-skeleton', '__root__'], true)) {
            return \substr($name, (int) \strrpos($name, '/') + (\str_contains($name, '/') ? 1 : 0));
        }
        $dir = self::projectDir();
        return $dir !== null ? \basename($dir) : \basename((string) ($_SERVER['SCRIPT_FILENAME'] ?? 'php-app'), '.php');
    }

    /** A commit SHA from CI or the host, else the commit the app was installed from, else composer.json's version. */
    private static function defaultVersion(): string
    {
        foreach (['ARGUS_SERVICE_VERSION', 'OTEL_SERVICE_VERSION', 'SOURCE_VERSION', 'GIT_COMMIT', 'GITHUB_SHA', 'CI_COMMIT_SHA',
            'BUILD_SOURCEVERSION', 'VERCEL_GIT_COMMIT_SHA', 'RENDER_GIT_COMMIT', 'RAILWAY_GIT_COMMIT_SHA', 'HEROKU_SLUG_COMMIT',
            'COMMIT_SHA', 'K_REVISION', 'FORGE_DEPLOY_COMMIT'] as $n) {
            $v = self::env($n);
            if ($v !== null) {
                return \preg_match('/^[0-9a-f]{40}$/i', $v) ? \substr($v, 0, 12) : $v;
            }
        }
        $root = self::rootPackage();
        $ref = (string) ($root['reference'] ?? '');
        if (\preg_match('/^[0-9a-f]{40}$/i', $ref)) {
            return \substr($ref, 0, 12);
        }
        $v = (string) ($root['pretty_version'] ?? '');
        return ($v === '' || \str_contains($v, 'no-version-set') || \str_starts_with($v, 'dev-')) ? '' : $v;
    }

    /** @return array<string, mixed> */
    private static function rootPackage(): array
    {
        return \class_exists(\Composer\InstalledVersions::class, false) || \class_exists(\Composer\InstalledVersions::class)
            ? \Composer\InstalledVersions::getRootPackage() : [];
    }

    private static function projectDir(): ?string
    {
        $root = self::rootPackage();
        $dir = isset($root['install_path']) ? \realpath((string) $root['install_path']) : false;
        return $dir === false ? null : $dir;
    }
}
