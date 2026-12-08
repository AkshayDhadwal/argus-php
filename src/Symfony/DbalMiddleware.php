<?php

declare(strict_types=1);

namespace Argus\Apm\Symfony;

use Argus\Apm\Clock;
use Argus\Apm\Db;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;

/** Doctrine DBAL 4: a span per query (Doctrine ORM's queries are DBAL's). Registered by the bundle with doctrine.middleware. */
final class DbalMiddleware implements Middleware
{
    public static function supported(): bool
    {
        if (!\interface_exists(Middleware::class) || !\class_exists(Driver\Middleware\AbstractConnectionMiddleware::class)) {
            return false;
        }
        // DBAL 4 (exec returns int|string); DBAL 3's signatures differ.
        $t = (new \ReflectionMethod(Driver\Middleware\AbstractConnectionMiddleware::class, 'exec'))->getReturnType();
        return $t instanceof \ReflectionUnionType;
    }

    public function wrap(Driver $driver): Driver
    {
        return new DbalDriver($driver);
    }
}

/** @internal */
final class DbalDriver extends Driver\Middleware\AbstractDriverMiddleware
{
    public function connect(array $params): Driver\Connection
    {
        $info = [Db::system((string) ($params['driver'] ?? (isset($params['driverClass']) ? 'sql' : 'sql'))),
            isset($params['dbname']) ? (string) $params['dbname'] : (isset($params['path']) ? \basename((string) $params['path']) : null),
            isset($params['host']) ? (string) $params['host'] : null];
        return new DbalConnection(parent::connect($params), $info);
    }
}

/** @internal */
final class DbalConnection extends Driver\Middleware\AbstractConnectionMiddleware
{
    public function __construct(Driver\Connection $c, private readonly array $info)
    {
        parent::__construct($c);
    }

    public function prepare(string $sql): Driver\Statement
    {
        return new DbalStatement(parent::prepare($sql), $sql, $this->info);
    }

    public function query(string $sql): Driver\Result
    {
        return DbalStatement::timed($sql, $this->info, fn () => parent::query($sql));
    }

    public function exec(string $sql): int|string
    {
        return DbalStatement::timed($sql, $this->info, fn () => parent::exec($sql));
    }
}

/** @internal */
final class DbalStatement extends Driver\Middleware\AbstractStatementMiddleware
{
    public function __construct(Driver\Statement $s, private readonly string $sql, private readonly array $info)
    {
        parent::__construct($s);
    }

    public function execute(): Driver\Result
    {
        return self::timed($this->sql, $this->info, fn () => parent::execute());
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public static function timed(string $sql, array $info, callable $fn): mixed
    {
        $start = Clock::now();
        try {
            $r = $fn();
        } catch (\Throwable $e) {
            Db::span($sql, $info[0], $info[1], $info[2], $start, Clock::now(), $e);
            throw $e;
        }
        Db::span($sql, $info[0], $info[1], $info[2], $start, Clock::now());
        return $r;
    }
}
