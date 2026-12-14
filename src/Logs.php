<?php

declare(strict_types=1);

namespace Argus\Apm;

/** PSR-3 / Monolog records to OpenTelemetry log records. */
final class Logs
{
    private const LEVELS = [
        'trace' => 1, 'debug' => 5, 'info' => 9, 'information' => 9, 'notice' => 10, 'warning' => 13, 'warn' => 13,
        'error' => 17, 'critical' => 18, 'alert' => 19, 'emergency' => 21, 'fatal' => 21,
    ];
    private const TEXT = [1 => 'TRACE', 5 => 'DEBUG', 9 => 'INFO', 10 => 'NOTICE', 13 => 'WARN', 17 => 'ERROR', 18 => 'CRITICAL', 19 => 'ALERT', 21 => 'FATAL'];

    public static function severity(string|int $level): int
    {
        if (\is_int($level)) {
            // Monolog's numeric levels: 100 debug … 600 emergency.
            return match (true) {
                $level >= 600 => 21, $level >= 550 => 19, $level >= 500 => 18, $level >= 400 => 17,
                $level >= 300 => 13, $level >= 250 => 10, $level >= 200 => 9, default => 5,
            };
        }
        return self::LEVELS[\strtolower(\trim($level))] ?? 9;
    }

    public static function text(int $severity): string
    {
        return self::TEXT[$severity] ?? 'INFO';
    }

    /** Logs pass from the configured level (ARGUS_LOG_LEVEL, read when the first record arrives: after .env is loaded). */
    public static function enabled(int $severity): bool
    {
        $c = Argus::config();
        if ($c === null || $c->disabled) {
            return false;
        }
        return $severity >= 17 || ($c->captureLogs && $severity >= $c->logLevel);
    }

    private const MASK = '[REDACTED]';

    /**
     * Whether a context key or placeholder name says its value is a secret (password, token, api_key, authorization...):
     * words split on . _ - and at CamelCase, as the Argus server does. Such values are never put into a message or sent.
     */
    public static function isSecretName(string $name): bool
    {
        $n = \strtolower((string) \preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $name));
        if (\in_array($n, ['gen_ai.token.type', 'token.type', 'token_type', 'gen_ai_token_type'], true)) {
            return false;
        }
        return \preg_match('/(^|[._\-])(password|passwd|pwd|passphrase|secret|token|api[_-]?key|apikey|access[_-]?key|private[_-]?key|credentials?|authorization|cookie|set-cookie|auth[_-]?token|client[_-]?secret)($|[._\-])/', $n) === 1;
    }

    /**
     * A PSR-3 record: "{placeholder}" values filled in, scalar context values as attributes, an exception in
     * context['exception'] reported as the error (once).
     *
     * @param array<string, mixed> $context
     */
    public static function record(string|int $level, string|\Stringable $message, array $context = [], string $category = 'app'): void
    {
        $sev = self::severity($level);
        if (!self::enabled($sev)) {
            return;
        }
        $message = (string) $message;
        if (\str_contains($message, '{')) {
            $message = \preg_replace_callback('/\{([A-Za-z0-9_.]+)\}/', static function ($m) use ($context) {
                $v = $context[$m[1]] ?? null;
                if ($v !== null && self::isSecretName($m[1])) {
                    return self::MASK; // "{password}" must not put the password into the message
                }
                return $v === null || \is_array($v) || (\is_object($v) && !$v instanceof \Stringable) ? $m[0] : (string) $v;
            }, $message) ?? $message;
        }
        $attrs = [];
        $exception = null;
        foreach ($context as $k => $v) {
            if ($k === 'exception' && $v instanceof \Throwable) {
                $exception = $v;
            } elseif (\is_scalar($v) || $v instanceof \Stringable) {
                $attrs[(string) $k] = self::isSecretName((string) $k) ? self::MASK : (\is_string($v) || \is_scalar($v) ? $v : (string) $v);
            }
        }
        if ($exception !== null) {
            // Laravel's own error reporting logs "$e->getMessage()" as the message text: with the exception's values in it.
            $raw = $exception->getMessage();
            $safe = Errors::message($exception);
            if ($raw !== '' && $safe !== $raw) {
                $message = \str_replace($raw, $safe, $message);
            }
        }
        $isError = false;
        if ($exception !== null && $sev >= 17 && (Argus::config()?->captureErrors ?? true) && !Errors::isClientError($exception) && !Errors::seen($exception::class, Errors::message($exception))) {
            $attrs = Errors::attributes($exception) + $attrs;
            Recorder::current()?->addException($exception);
            $isError = true;
        }
        if ($message === '' && $exception !== null) {
            $message = $exception::class . ': ' . Errors::message($exception);
        }
        Recorder::log($sev, $message, $attrs, $category, $isError);
    }
}
