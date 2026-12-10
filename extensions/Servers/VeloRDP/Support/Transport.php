<?php

namespace Paymenter\Extensions\Servers\VeloRDP\Support;

/**
 * Sends one HTTP request. The extension uses LaravelTransport; the tests use a fake
 * one, so every request the client builds can be checked without a network.
 */
interface Transport
{
    /**
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     *         Header names are lower case.
     * @throws ApiException when no HTTP answer came back (DNS, TLS, timeout)
     */
    public function send(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): array;
}
