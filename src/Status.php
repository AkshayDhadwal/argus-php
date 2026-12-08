<?php

declare(strict_types=1);

namespace Argus\Apm;

/** Whether Argus is monitoring this app, and if not, why. */
final class Status
{
    public function __construct(public readonly bool $started, public readonly ?string $reason)
    {
    }
}
