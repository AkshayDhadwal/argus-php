<?php

declare(strict_types=1);

namespace Argus\Apm;

/**
 * A minimal OTLP protobuf encoder for the three export requests (traces, logs, metrics). Written here rather than
 * taken from google/protobuf because a PHP request pays for every class it loads, and because two encoded export
 * requests concatenated are one valid request (protobuf merges repeated fields): requests are spooled by appending
 * their bytes to a file and sent together (Spool.php).
 *
 * Field numbers: opentelemetry-proto v1 (collector/{trace,logs,metrics}/v1, common/v1, resource/v1).
 */
final class Otlp
{
    public const KIND_INTERNAL = 1;
    public const KIND_SERVER = 2;
    public const KIND_CLIENT = 3;
    public const KIND_PRODUCER = 4;
    public const KIND_CONSUMER = 5;

    public static function varint(int $v): string
    {
        $out = '';
        // Negative int64 values are ten bytes in two's complement.
        if ($v < 0) {
            for ($i = 0; $i < 9; $i++) {
                $out .= \chr(($v & 0x7f) | 0x80);
                $v >>= 7;
            }
            return $out . \chr(1);
        }
        while ($v > 0x7f) {
            $out .= \chr(($v & 0x7f) | 0x80);
            $v >>= 7;
        }
        return $out . \chr($v);
    }

    private static function key(int $field, int $wire): string
    {
        return self::varint(($field << 3) | $wire);
    }

    public static function bytes(int $field, string $v): string
    {
        return self::key($field, 2) . self::varint(\strlen($v)) . $v;
    }

    public static function uint(int $field, int $v): string
    {
        return $v === 0 ? '' : self::key($field, 0) . self::varint($v);
    }

    public static function fixed64(int $field, int $v): string
    {
        return self::key($field, 1) . \pack('P', $v);
    }

    public static function fixed32(int $field, int $v): string
    {
        return self::key($field, 5) . \pack('V', $v);
    }

    public static function double(int $field, float $v): string
    {
        return self::key($field, 1) . \pack('e', $v);
    }

    /** common.v1.AnyValue */
    public static function anyValue(mixed $v): string
    {
        return match (true) {
            \is_bool($v) => self::key(2, 0) . ($v ? "\x01" : "\x00"),
            \is_int($v) => self::key(3, 0) . self::varint($v),
            \is_float($v) => self::double(4, $v),
            \is_array($v) && \array_is_list($v) => self::bytes(5, \implode('', \array_map(fn ($x) => self::bytes(1, self::anyValue($x)), $v))),
            \is_array($v) => self::bytes(6, self::attributes(1, $v)),
            default => self::bytes(1, self::stringOf($v)),
        };
    }

    public static function stringOf(mixed $v): string
    {
        if (\is_string($v)) {
            return $v;
        }
        if ($v === null) {
            return '';
        }
        if ($v instanceof \Stringable || \is_scalar($v)) {
            return (string) $v;
        }
        if ($v instanceof \DateTimeInterface) {
            return $v->format(\DATE_RFC3339_EXTENDED);
        }
        return \get_debug_type($v);
    }

    /** Repeated common.v1.KeyValue under field $field. Null values are left out. */
    public static function attributes(int $field, array $attrs): string
    {
        $out = '';
        foreach ($attrs as $k => $v) {
            if ($v === null) {
                continue;
            }
            $out .= self::bytes($field, self::bytes(1, (string) $k) . self::bytes(2, self::anyValue($v)));
        }
        return $out;
    }

    private static function resource(array $resource): string
    {
        return self::bytes(1, self::attributes(1, $resource));
    }

    private static function scope(): string
    {
        return self::bytes(1, self::bytes(1, 'argus-php') . self::bytes(2, Argus::VERSION));
    }

    /** collector.trace.v1.ExportTraceServiceRequest with one resource and one scope. */
    public static function traces(array $resource, array $spans): string
    {
        $body = '';
        foreach ($spans as $s) {
            $body .= self::bytes(2, self::span($s));
        }
        return self::bytes(1, self::resource($resource) . self::bytes(2, self::scope() . $body));
    }

    private static function span(Span $s): string
    {
        $out = self::bytes(1, $s->traceId) . self::bytes(2, $s->spanId);
        if ($s->parentId !== '') {
            $out .= self::bytes(4, $s->parentId);
        }
        $out .= self::bytes(5, $s->name) . self::uint(6, $s->kind)
            . self::fixed64(7, $s->start) . self::fixed64(8, $s->end ?? $s->start)
            . self::attributes(9, $s->attributes);
        foreach ($s->events as [$name, $time, $attrs]) {
            $out .= self::bytes(11, self::fixed64(1, $time) . self::bytes(2, $name) . self::attributes(3, $attrs));
        }
        if ($s->status !== 0) {
            $out .= self::bytes(15, ($s->statusMessage !== '' ? self::bytes(2, $s->statusMessage) : '') . self::uint(3, $s->status));
        }
        return $out . self::fixed32(16, 0x100 | ($s->remoteParent ? 0x200 : 0) | 1);
    }

    /**
     * collector.logs.v1.ExportLogsServiceRequest. Each record: [timeNs, severityNumber, severityText, body, attrs,
     * traceId, spanId, category].
     */
    public static function logs(array $resource, array $records): string
    {
        $byScope = [];
        foreach ($records as $r) {
            $byScope[$r[7] ?? 'app'][] = $r;
        }
        $scopes = '';
        foreach ($byScope as $category => $list) {
            $body = '';
            foreach ($list as [$time, $sev, $text, $msg, $attrs, $trace, $span]) {
                $rec = self::fixed64(1, $time) . self::uint(2, $sev) . self::bytes(3, $text) . self::bytes(5, self::anyValue($msg))
                    . self::attributes(6, $attrs) . self::fixed64(11, $time);
                if ($trace !== '') {
                    $rec .= self::bytes(9, $trace) . self::bytes(10, $span) . self::fixed32(8, 1);
                }
                $body .= self::bytes(2, $rec);
            }
            $scope = self::bytes(1, self::bytes(1, (string) $category));
            $scopes .= self::bytes(2, $scope . $body);
        }
        return self::bytes(1, self::resource($resource) . $scopes);
    }

    /**
     * collector.metrics.v1.ExportMetricsServiceRequest. $metrics: list of
     * ['name','unit','description','type' => histogram|sum|gauge, 'points' => [[attrs, value|histogram], …]].
     */
    public static function metrics(array $resource, array $metrics, int $startNs, int $nowNs): string
    {
        $body = '';
        foreach ($metrics as $m) {
            $points = '';
            foreach ($m['points'] as [$attrs, $v]) {
                if ($m['type'] === 'histogram') {
                    $pt = self::fixed64(2, $startNs) . self::fixed64(3, $nowNs) . self::fixed64(4, $v['count']) . self::double(5, $v['sum'])
                        . self::bytes(6, \implode('', \array_map(fn ($c) => \pack('P', $c), $v['buckets'])))
                        . self::bytes(7, \implode('', \array_map(fn ($b) => \pack('e', $b), $m['bounds'])))
                        . self::attributes(9, $attrs);
                    if ($v['count'] > 0) {
                        $pt .= self::double(11, $v['min']) . self::double(12, $v['max']);
                    }
                    $points .= self::bytes(1, $pt);
                } else {
                    $value = \is_int($v) ? self::key(6, 1) . \pack('P', $v) : self::double(4, (float) $v);
                    $start = $m['type'] === 'sum' ? self::fixed64(2, $startNs) : '';
                    $points .= self::bytes(1, $start . self::fixed64(3, $nowNs) . $value . self::attributes(7, $attrs));
                }
            }
            $data = match ($m['type']) {
                'histogram' => self::bytes(9, $points . self::uint(2, 2)),
                'sum' => self::bytes(7, $points . self::uint(2, 2) . self::key(3, 0) . "\x01"),
                default => self::bytes(5, $points),
            };
            $body .= self::bytes(2, self::bytes(1, $m['name']) . self::bytes(2, $m['description'] ?? '') . self::bytes(3, $m['unit'] ?? '') . $data);
        }
        return self::bytes(1, self::resource($resource) . self::bytes(2, self::scope() . $body));
    }
}
