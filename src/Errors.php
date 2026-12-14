<?php

declare(strict_types=1);

namespace Argus\Apm;

/**
 * Every error becomes one ERROR (or FATAL) log record with exception.* attributes and the request's trace, however
 * it surfaced: logged by the framework (Laravel's and Symfony's exception handlers log what they report), noted by
 * the framework integration, passed to Argus::captureException(), or fatal (an uncaught exception or a PHP fatal
 * error, read from error_get_last() when the script ends: PHP's own handling, output and exit code are unchanged).
 * The same error twice in one trace (the framework's log of it and the failed request) is sent once.
 */
final class Errors
{
    /** @var array<string, true> */
    private static array $seen = [];

    /** ARGUS_CAPTURE_ERRORS=false: no error reports (failed requests still count as failed). */
    private static function enabled(): bool
    {
        $c = Argus::config();
        return $c !== null && !$c->disabled && $c->captureErrors;
    }
    /** @var array<string, true> messages of reported errors, to match the fatal error PHP reports for an uncaught one */
    private static array $messages = [];

    private const FATAL = \E_ERROR | \E_PARSE | \E_CORE_ERROR | \E_COMPILE_ERROR | \E_USER_ERROR | \E_RECOVERABLE_ERROR;

    /**
     * The message to report for an exception. Laravel's QueryException writes the query's BOUND VALUES into its message
     * ("... SQL: select * from users where email = 'ada@example.com'"), and PostgreSQL adds the offending row ("DETAIL: Key
     * (email)=(ada@example.com) already exists"). Both are customer data, so for a database exception the SQL is reported with
     * its placeholders (getSql()) and the driver's DETAIL line is dropped.
     */
    public static function message(\Throwable $e): string
    {
        $m = $e->getMessage();
        if (!\is_a($e, 'Illuminate\\Database\\QueryException') || !\method_exists($e, 'getSql')) {
            return $m;
        }
        $cut = \strrpos($m, ' (Connection:');
        $head = $cut !== false ? \substr($m, 0, $cut) : ($e->getPrevious()?->getMessage() ?? '');
        $head = \preg_replace('/\s*DETAIL:.*$/s', '', $head) ?? $head;
        $conn = \method_exists($e, 'getConnectionName') ? (string) $e->getConnectionName() : '';
        return $head . ' (' . ($conn !== '' ? 'Connection: ' . $conn . ', ' : '') . 'SQL: ' . $e->getSql() . ')';
    }

    /** (string) $e with the message replaced by the reported one; the chain of previous exceptions is shown as PHP prints it. */
    public static function render(\Throwable $e): string
    {
        $text = (string) $e;
        $m = $e->getMessage();
        $safe = self::message($e);
        if ($safe !== $m && $m !== '') {
            $text = \str_replace($m, $safe, $text);
        }
        // the driver's own exception is in the chain too: its DETAIL line holds the row
        return \str_contains($text, 'SQLSTATE[') ? (\preg_replace('/\bDETAIL:[^\n]*/', 'DETAIL: [REDACTED]', $text) ?? $text) : $text;
    }

    /** @return array<string, mixed> */
    public static function attributes(\Throwable $e): array
    {
        return [
            'event.name' => 'exception',
            'exception.type' => $e::class,
            'exception.message' => self::message($e),
            'exception.stacktrace' => self::render($e),
        ];
    }

    private static function key(string $trace, string $type, string $message): string
    {
        return $trace . '|' . $type . '|' . \substr($message, 0, 200);
    }

    /** True when this error was reported in this trace already; remembers it otherwise. */
    public static function seen(string $type, string $message): bool
    {
        $k = self::key(Recorder::traceKey(), $type, $message);
        if (isset(self::$seen[$k])) {
            return true;
        }
        self::$seen[$k] = true;
        self::$messages[\substr($message, 0, 200)] = true;
        return false;
    }

    /** Forget the errors of a trace that ended (long-running workers: one trace per job). */
    public static function reset(): void
    {
        self::$seen = [];
        self::$messages = [];
    }

    /**
     * An HTTP exception with a 4xx status (Symfony's and Laravel's NotFoundHttpException, AccessDeniedHttpException…):
     * the framework answered the client, nothing failed. Symfony logs these at ERROR; they are not reported as errors.
     */
    public static function isClientError(\Throwable $e): bool
    {
        return \is_a($e, 'Symfony\\Component\\HttpKernel\\Exception\\HttpExceptionInterface')
            && \method_exists($e, 'getStatusCode') && $e->getStatusCode() < 500;
    }

    /** @param array<string, mixed> $extra */
    public static function capture(\Throwable $e, bool $fatal = false, array $extra = []): bool
    {
        if (!self::enabled() || self::seen($e::class, self::message($e))) {
            return false;
        }
        Recorder::current()?->addException($e);
        Recorder::log($fatal ? 21 : 17, $e::class . ': ' . self::message($e), self::attributes($e) + $extra, 'Argus.Apm', true);
        return true;
    }

    /**
     * The script ended on a fatal error: an uncaught exception ("Uncaught Foo\Bar: message in file:line ... thrown")
     * or a PHP fatal error (memory exhausted, time limit, a parse error in an included file).
     *
     * @param array{type: int, message: string, file: string, line: int}|null $last
     */
    public static function fromShutdown(?array $last): ?string
    {
        if (!self::enabled() || $last === null || !($last['type'] & self::FATAL)) {
            return null;
        }
        $msg = $last['message'];
        $file = $last['file'];
        $line = $last['line'];
        if (\str_starts_with($msg, 'Uncaught ')) {
            // "Uncaught <Class>: <message> in <file>:<line>\nStack trace:\n…\n  thrown"
            $rest = \substr($msg, 9);
            $colon = \strpos($rest, ': ');
            $type = $colon === false ? 'Exception' : \substr($rest, 0, $colon);
            $tail = " in $file:$line";
            $end = \strpos($rest, $tail . "\nStack trace:");
            $message = $colon === false ? $rest : \substr($rest, $colon + 2, ($end === false ? \strlen($rest) : $end) - $colon - 2);
            $stack = $type . ': ' . $message . $tail . (($s = \strpos($rest, "\nStack trace:")) !== false ? \substr($rest, $s) : '');
            $stack = \preg_replace('/\n\s+thrown$/', '', $stack) ?? $stack;
        } else {
            $type = match ($last['type']) {
                \E_PARSE => 'PHP Parse error',
                \E_COMPILE_ERROR, \E_CORE_ERROR => 'PHP Compile error',
                default => 'PHP Fatal error',
            };
            $message = $msg;
            $stack = "$type: $msg in $file:$line";
        }
        // The framework may have reported it already (Laravel's shutdown handler reports fatal errors).
        if (isset(self::$messages[\substr($message, 0, 200)]) || self::seen($type, $message)) {
            return $type;
        }
        Recorder::log(21, "$type: $message", [
            'event.name' => 'exception',
            'exception.type' => $type,
            'exception.message' => $message,
            'exception.stacktrace' => $stack,
            'code.file.path' => $file,
            'code.line.number' => $line,
        ], 'Argus.Apm', true);
        return $type;
    }
}
