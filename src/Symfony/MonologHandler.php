<?php

declare(strict_types=1);

namespace Argus\Apm\Symfony;

use Argus\Apm\Logs;

/**
 * A Monolog handler (Monolog 2 and 3) on every channel: your app's records at INFO and above (ARGUS_LOG_LEVEL), and
 * Symfony's own channels at WARNING and above. Records with an exception are reported as errors. It never stops a
 * record from reaching your other handlers.
 */
final class MonologHandler implements \Monolog\Handler\HandlerInterface
{
    /** Symfony's and its bundles' channels: chatty at INFO (routing matches, deprecations, every query). */
    private const FRAMEWORK = ['request', 'php', 'deprecation', 'event', 'doctrine', 'security', 'cache', 'router',
        'translation', 'messenger', 'console', 'http_client', 'mailer', 'lock', 'profiler', 'debug', 'snc_redis'];

    public function isHandling($record): bool
    {
        return true;
    }

    public function handle($record): bool
    {
        try {
            if (\is_array($record)) {
                $level = (int) $record['level'];
                [$message, $context, $channel] = [(string) $record['message'], (array) ($record['context'] ?? []), (string) ($record['channel'] ?? 'app')];
            } else {
                $level = $record->level->value;
                [$message, $context, $channel] = [$record->message, $record->context, $record->channel];
            }
            if ($level < 300 && \in_array($channel, self::FRAMEWORK, true)) {
                return false;
            }
            Logs::record($level, $message, $context, $channel);
        } catch (\Throwable) {
        }
        return false;
    }

    public function handleBatch(array $records): void
    {
        foreach ($records as $r) {
            $this->handle($r);
        }
    }

    public function close(): void
    {
    }
}
