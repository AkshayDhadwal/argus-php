<?php

declare(strict_types=1);

namespace Argus\Apm;

/** OTLP/HTTP protobuf, gzip-compressed, the signals in parallel (curl_multi), within one deadline. */
final class Http
{
    /**
     * @param array<string, string> $payloads name => encoded export request (traces, logs, errors, metrics)
     * @return array<string, array{int, string}> name => [HTTP status or 0, error]
     */
    public static function postAll(Config $c, array $payloads, float $deadline): array
    {
        $paths = ['traces' => '/v1/traces', 'logs' => '/v1/logs', 'errors' => '/v1/logs', 'metrics' => '/v1/metrics'];
        $ms = (int) \max(100, ($deadline - \microtime(true)) * 1000);
        $mh = \curl_multi_init();
        $handles = [];
        foreach ($payloads as $name => $body) {
            $h = \curl_init($c->endpoint . $paths[$name]);
            \curl_setopt_array($h, [
                \CURLOPT_POST => true,
                \CURLOPT_POSTFIELDS => \gzencode($body, 1),
                \CURLOPT_HTTPHEADER => [
                    'Content-Type: application/x-protobuf',
                    'Content-Encoding: gzip',
                    'Authorization: Bearer ' . $c->apiKey,
                    'User-Agent: argus-php/' . Argus::VERSION,
                ],
                \CURLOPT_RETURNTRANSFER => true,
                \CURLOPT_CONNECTTIMEOUT_MS => \min(1000, $ms),
                \CURLOPT_TIMEOUT_MS => $ms,
                \CURLOPT_NOSIGNAL => true,
            ]);
            \curl_multi_add_handle($mh, $h);
            $handles[$name] = $h;
        }
        do {
            $status = \curl_multi_exec($mh, $running);
            if ($running) {
                \curl_multi_select($mh, 0.05);
            }
        } while ($running && $status === \CURLM_OK && \microtime(true) < $deadline + 0.05);
        $out = [];
        foreach ($handles as $name => $h) {
            $out[$name] = [(int) \curl_getinfo($h, \CURLINFO_RESPONSE_CODE), \curl_error($h)];
            if ($out[$name][0] === 0 && $out[$name][1] === '') {
                $out[$name][1] = 'timed out';
            }
            \curl_multi_remove_handle($mh, $h);
            \curl_close($h);
        }
        \curl_multi_close($mh);
        return $out;
    }
}
