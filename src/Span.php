<?php

declare(strict_types=1);

namespace Argus\Apm;

/** A span being recorded in this request. Times are Unix nanoseconds. */
final class Span
{
    public ?int $end = null;
    /** @var array<string, mixed> */
    public array $attributes = [];
    /** @var list<array{string, int, array<string, mixed>}> */
    public array $events = [];
    /** 0 unset, 1 ok, 2 error */
    public int $status = 0;
    public string $statusMessage = '';
    public bool $remoteParent = false;

    public function __construct(
        public string $name,
        public int $kind,
        public string $traceId,
        public string $spanId,
        public string $parentId,
        public int $start,
    ) {
    }

    public function setAttribute(string $key, mixed $value): self
    {
        $this->attributes[$key] = $value;
        return $this;
    }

    public function fail(string $message = ''): self
    {
        $this->status = 2;
        $this->statusMessage = $message;
        return $this;
    }

    public function addException(\Throwable $e): void
    {
        $this->events[] = ['exception', Clock::now(), Errors::attributes($e)];
    }

    public function finish(?int $end = null): void
    {
        $this->end ??= $end ?? Clock::now();
    }

    /** W3C traceparent for outgoing calls made inside this span. */
    public function traceparent(bool $sampled): string
    {
        return '00-' . \bin2hex($this->traceId) . '-' . \bin2hex($this->spanId) . ($sampled ? '-01' : '-00');
    }
}
