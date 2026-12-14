<?php

declare(strict_types=1);

namespace Argus\Apm;

/** Database query spans, shared by the Laravel and Doctrine integrations. */
final class Db
{
    /** db.system.name for a driver name (Laravel's "pgsql", Doctrine's "pdo_pgsql"…). */
    public static function system(string $driver): string
    {
        $d = \preg_replace('/^pdo_/', '', \strtolower($driver)) ?? $driver;
        return match ($d) {
            'pgsql', 'postgres', 'postgresql' => 'postgresql',
            'mysql', 'mysqli' => 'mysql',
            'mariadb' => 'mariadb',
            'sqlite', 'sqlite3' => 'sqlite',
            'sqlsrv', 'dblib' => 'microsoft.sql_server',
            'oci', 'oci8' => 'oracle.db',
            'ibm_db2' => 'ibm.db2',
            default => $d,
        };
    }

    /** "SELECT orders": the span name OpenTelemetry's conventions give a query (operation and table). */
    public static function name(string $sql, string $system): string
    {
        $op = \strtoupper((string) \strtok(\ltrim($sql), " \n\t("));
        if ($op === '') {
            return $system;
        }
        $re = match ($op) {
            'SELECT', 'DELETE' => '/\bfrom\s+[`"\[]?([A-Za-z_][\w.]*)/i',
            'INSERT', 'REPLACE' => '/\binto\s+[`"\[]?([A-Za-z_][\w.]*)/i',
            'UPDATE' => '/^\s*update\s+[`"\[]?([A-Za-z_][\w.]*)/i',
            default => null,
        };
        return $re !== null && \preg_match($re, $sql, $m) ? "$op {$m[1]}" : $op;
    }

    /** A query that took from $start to $end (ns), as a CLIENT span of the current trace. */
    public static function span(string $sql, string $system, ?string $namespace, ?string $host, int $start, int $end, ?\Throwable $error = null): void
    {
        $s = Recorder::startSpan(self::name($sql, $system), Otlp::KIND_CLIENT, [
            'db.system.name' => $system,
            'db.namespace' => $namespace === '' ? null : $namespace,
            'db.operation.name' => \strtoupper((string) \strtok(\ltrim($sql), " \n\t(")) ?: null,
            'db.query.text' => \strlen($sql) > 4096 ? \substr($sql, 0, 4096) : $sql,
            'server.address' => $host === '' ? null : $host,
        ], $start);
        if ($s === null) {
            return;
        }
        if ($error !== null) {
            $s->setAttribute('error.type', $error::class)->fail(Errors::message($error));
        }
        $s->end = $end;
        Recorder::done($s);
    }
}
