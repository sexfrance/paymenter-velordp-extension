<?php

namespace Paymenter\Extensions\Servers\VeloRDP\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * The real transport inside Paymenter: Laravel's HTTP client. No redirects
 * are followed, and a 4xx or 5xx answer is returned, not thrown, so the API
 * client can read VeloRDP's error message.
 */
final class LaravelTransport implements Transport
{
    public function send(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): array
    {
        try {
            $request = Http::withHeaders($headers)
                ->timeout(max(1, $timeoutSeconds))
                ->connectTimeout(10)
                ->withOptions(['allow_redirects' => false]);
            if ($body !== null) {
                $request = $request->withBody($body, $headers['Content-Type'] ?? 'application/json');
            }
            $response = $request->send($method, $url);
        } catch (ConnectionException $e) {
            $timedOut = stripos($e->getMessage(), 'timed out') !== false;
            throw new ApiException(
                $timedOut
                    ? 'VeloRDP did not answer in time. The request may still finish: check the server before trying again.'
                    : 'Could not reach VeloRDP. Check that this server can make outgoing HTTPS requests.',
                0,
                'network_error',
                null,
                $e
            );
        }

        $received = [];
        foreach ($response->headers() as $name => $values) {
            $received[strtolower((string) $name)] = is_array($values) ? (string) ($values[0] ?? '') : (string) $values;
        }

        return ['status' => $response->status(), 'headers' => $received, 'body' => $response->body()];
    }
}
