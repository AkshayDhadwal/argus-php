<?php

declare(strict_types=1);

namespace Argus\Apm;

final class Clock
{
    public static function now(): int
    {
        return (int) (\microtime(true) * 1e9);
    }

    public static function fromSeconds(float $s): int
    {
        return (int) ($s * 1e9);
    }
}
