<?php

namespace Paymenter\Extensions\Servers\VeloRDP\Tests;

use Paymenter\Extensions\Servers\VeloRDP\Support\ApiException;
use Paymenter\Extensions\Servers\VeloRDP\Support\Transport;

/**
 * Records every request and answers with queued responses, so the tests can
 * check exactly what the client sends without a network.
 */
final class FakeTransport implements Transport
{
    /** @var array<int, array{method: string, url: string, headers: array<string, string>, body: ?string, timeout: int}> */
    public $requests = [];

    /** @var array<int, array{status: int, headers: array<string, string>, body: string}|ApiException> */
    private $queue = [];

    /**
     * @param array<string, mixed>|string $body JSON-encoded when an array
     * @param array<string, string> $headers
     */
    public function respond(int $status, $body, array $headers = []): self
    {
        $this->queue[] = [
            'status' => $status,
            'headers' => $headers,
            'body' => is_array($body) ? (string) json_encode($body) : $body,
        ];
        return $this;
    }

    public function fail(ApiException $e): self
    {
        $this->queue[] = $e;
        return $this;
    }

    public function send(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): array
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body, 'timeout' => $timeoutSeconds];
        $next = array_shift($this->queue);
        if ($next === null) {
            throw new \LogicException('No response queued for ' . $method . ' ' . $url);
        }
        if ($next instanceof ApiException) {
            throw $next;
        }
        return $next;
    }

    /** @return array{method: string, url: string, headers: array<string, string>, body: ?string, timeout: int} */
    public function last(): array
    {
        $last = end($this->requests);
        if ($last === false) {
            throw new \LogicException('No request was sent.');
        }
        return $last;
    }

    /** @return array<string, mixed>|null */
    public function lastJson(): ?array
    {
        $body = $this->last()['body'];
        return $body === null ? null : json_decode($body, true);
    }
}
