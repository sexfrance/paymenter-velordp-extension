<?php

namespace Paymenter\Extensions\Servers\VeloRDP\Support;

/**
 * A small client for the VeloRDP API v1 (https://velordp.cloud/docs/api).
 *
 * Every call sends the reseller's `velo_` token as a bearer token. Calls that
 * move money (orders, extensions, upgrades) carry an Idempotency-Key: repeat
 * one with the same key and VeloRDP carries it out once and replays the
 * first answer, so a timeout or a double click never charges twice.
 *
 * Errors come back as ApiException with the API's own message and code.
 */
final class ApiClient
{
    public const DEFAULT_HOST = 'velordp.cloud';
    public const VERSION = '1.0.0';

    /** A reinstall waits for the rebuild, which takes several minutes. */
    public const REINSTALL_TIMEOUT = 900;
    public const DEFAULT_TIMEOUT = 30;

    /** @var string */
    private $token;

    /** @var string */
    private $baseUrl;

    /** @var Transport */
    private $transport;

    /** @var callable|null function (string $action, mixed $request, string $response, mixed $processed): void */
    private $logger;

    /** @var string */
    private $userAgent;

    public function __construct(string $token, string $baseUrl = '', ?Transport $transport = null, ?callable $logger = null, string $userAgent = 'VeloRDP-Paymenter')
    {
        $token = trim($token);
        if (!preg_match('/^velo_[A-Za-z0-9_-]+$/', $token)) {
            throw new ApiException(
                'The API token is missing or does not look right. It starts with "velo_": create one in your VeloRDP dashboard under Reseller > API tokens and paste it into the VeloRDP server settings in Paymenter.',
                0,
                'invalid_token_format'
            );
        }
        $this->token = $token;
        $this->baseUrl = self::baseUrl($baseUrl);
        $this->transport = $transport ?? new LaravelTransport();
        $this->logger = $logger;
        $this->userAgent = $userAgent . '/' . self::VERSION;
    }

    /**
     * The API base URL from what an admin typed: nothing (the default), a
     * host name ("velordp.cloud"), or a full URL. Always HTTPS, always ends
     * in /api/v1, never with a trailing slash.
     */
    public static function baseUrl(string $hostOrUrl): string
    {
        $value = trim($hostOrUrl);
        if ($value === '') {
            $value = self::DEFAULT_HOST;
        }
        if (strpos($value, '://') === false) {
            $value = 'https://' . $value;
        }
        $parts = parse_url($value);
        if (!is_array($parts) || empty($parts['host'])) {
            throw new ApiException('The VeloRDP hostname is not valid. Use velordp.cloud.', 0, 'invalid_host');
        }
        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            throw new ApiException('The VeloRDP address must use https://, so your token travels encrypted.', 0, 'invalid_host');
        }
        $host = strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $path = rtrim((string) ($parts['path'] ?? ''), '/');
        if (substr($path, -7) !== '/api/v1') {
            $path .= '/api/v1';
        }
        return 'https://' . $host . $path;
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    /** The token, so a logger can mask it. */
    public function getToken(): string
    {
        return $this->token;
    }

    /**
     * One API call.
     *
     * @param array<string, mixed>|null $body JSON body
     * @param array{idempotencyKey?: string, timeout?: int, query?: array<string, scalar>} $options
     * @return array<string, mixed> the decoded JSON answer
     * @throws ApiException
     */
    public function request(string $method, string $path, ?array $body = null, array $options = []): array
    {
        $method = strtoupper($method);
        $url = $this->baseUrl . '/' . ltrim($path, '/');
        if (!empty($options['query'])) {
            $url .= '?' . http_build_query($options['query'], '', '&', PHP_QUERY_RFC3986);
        }

        $headers = [
            'Authorization' => 'Bearer ' . $this->token,
            'Accept' => 'application/json',
            'User-Agent' => $this->userAgent,
        ];
        $payload = null;
        if ($body !== null) {
            $payload = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($payload === false) {
                throw new ApiException('The request could not be encoded as JSON.', 0, 'invalid_body');
            }
            $headers['Content-Type'] = 'application/json';
        }
        if (isset($options['idempotencyKey']) && $options['idempotencyKey'] !== '') {
            $headers['Idempotency-Key'] = $options['idempotencyKey'];
        }
        $timeout = isset($options['timeout']) ? (int) $options['timeout'] : self::DEFAULT_TIMEOUT;

        $action = $method . ' ' . $path;
        $logged = ['url' => $url, 'body' => $body];
        if (isset($headers['Idempotency-Key'])) {
            $logged['idempotencyKey'] = $headers['Idempotency-Key'];
        }

        try {
            $response = $this->transport->send($method, $url, $headers, $payload, $timeout);
        } catch (ApiException $e) {
            $this->log($action, $logged, $e->getMessage(), null);
            throw $e;
        }

        $status = (int) $response['status'];
        $raw = (string) $response['body'];
        $decoded = $raw === '' ? [] : json_decode($raw, true);
        $this->log($action, $logged, self::redact('HTTP ' . $status . "\n" . $raw, $decoded), self::redactDecoded($decoded));

        if ($status >= 200 && $status < 300 && is_array($decoded)) {
            return $decoded;
        }

        $retryAfter = null;
        $headersIn = $response['headers'];
        if (isset($headersIn['retry-after']) && is_numeric($headersIn['retry-after'])) {
            $retryAfter = (int) $headersIn['retry-after'];
        }
        if (is_array($decoded) && isset($decoded['error']) && is_array($decoded['error'])) {
            $code = isset($decoded['error']['code']) && is_string($decoded['error']['code']) ? $decoded['error']['code'] : 'http_' . $status;
            $message = isset($decoded['error']['message']) && is_string($decoded['error']['message'])
                ? $decoded['error']['message']
                : 'VeloRDP answered with HTTP ' . $status . '.';
            throw new ApiException($message, $status, $code, $retryAfter);
        }
        if ($status >= 200 && $status < 300) {
            throw new ApiException('VeloRDP sent an answer this module could not read. Try again in a moment.', $status, 'invalid_response');
        }
        throw new ApiException('VeloRDP answered with HTTP ' . $status . '. Try again in a moment.', $status, 'http_' . $status, $retryAfter);
    }

    // ---------------------------------------------------------------------
    // Account and catalogue
    // ---------------------------------------------------------------------

    /** @return array<string, mixed> { reseller: { status, discountPercent, ... } } */
    public function reseller(): array
    {
        return $this->request('GET', '/reseller');
    }

    /** @return array<string, mixed> { balance: { cents, amount, currency, locked } } */
    public function balance(): array
    {
        return $this->request('GET', '/balance');
    }

    /** @return array<string, mixed> { plans, images, addons, billingCycles } */
    public function catalog(): array
    {
        return $this->request('GET', '/catalog');
    }

    // ---------------------------------------------------------------------
    // Orders
    // ---------------------------------------------------------------------

    /**
     * Places an order, paid from the balance. The key makes it safe to repeat.
     *
     * @param array<string, mixed> $body see OrderBuilder
     * @return array<string, mixed> { order, pricing }
     */
    public function createOrder(array $body, string $idempotencyKey): array
    {
        unset($body['dryRun']);
        return $this->request('POST', '/orders', $body, ['idempotencyKey' => $idempotencyKey]);
    }

    /**
     * Prices an order without placing it. Nothing is stored or charged.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed> { dryRun, pricing, balance: { cents, coversIt } }
     */
    public function priceOrder(array $body): array
    {
        $body['dryRun'] = true;
        return $this->request('POST', '/orders', $body);
    }

    /** @return array<string, mixed> { order } */
    public function getOrder(string $orderId): array
    {
        return $this->request('GET', '/orders/' . rawurlencode($orderId));
    }

    // ---------------------------------------------------------------------
    // Servers
    // ---------------------------------------------------------------------

    /** @return array<string, mixed> { server, status } */
    public function getServer(string $serverId): array
    {
        return $this->request('GET', '/servers/' . rawurlencode($serverId));
    }

    /**
     * @param array<string, scalar> $filters clientLabel, q, status
     * @return array<string, mixed> { servers }
     */
    public function listServers(array $filters = []): array
    {
        return $this->request('GET', '/servers', null, ['query' => $filters]);
    }

    /** @return array<string, mixed> { server } */
    public function setClientLabel(string $serverId, ?string $label): array
    {
        return $this->request('PATCH', '/servers/' . rawurlencode($serverId), ['clientLabel' => $label]);
    }

    /** @param string $action start, stop or reboot */
    public function power(string $serverId, string $action): array
    {
        if (!in_array($action, ['start', 'stop', 'reboot'], true)) {
            throw new ApiException('The power action must be start, stop or reboot.', 0, 'invalid_action');
        }
        return $this->request('POST', '/servers/' . rawurlencode($serverId) . '/power', ['action' => $action]);
    }

    /**
     * Rebuilds the server with an OS image. Waits for the rebuild (minutes).
     *
     * @return array<string, mixed> { ok, status, credentials?: { username, password }, credentialsHidden? }
     */
    public function reinstall(string $serverId, string $os): array
    {
        return $this->request('POST', '/servers/' . rawurlencode($serverId) . '/reinstall', ['os' => $os], ['timeout' => self::REINSTALL_TIMEOUT]);
    }

    /** @return array<string, mixed> { ok, status, billing } */
    public function deleteServer(string $serverId): array
    {
        return $this->request('DELETE', '/servers/' . rawurlencode($serverId));
    }

    /**
     * Pays for more months from the balance (1 to 12 per call).
     *
     * @return array<string, mixed> { extension }
     */
    public function extend(string $serverId, int $months, string $idempotencyKey): array
    {
        return $this->request('POST', '/servers/' . rawurlencode($serverId) . '/extend', ['months' => $months], ['idempotencyKey' => $idempotencyKey]);
    }

    /** @return array<string, mixed> { options } */
    public function upgradeOptions(string $serverId): array
    {
        return $this->request('GET', '/servers/' . rawurlencode($serverId) . '/upgrade');
    }

    /**
     * Upgrades to a bigger plan ({ planId }) or size ({ size: { vcpu, ramGb, storageGb } }).
     *
     * @param array<string, mixed> $choice
     * @return array<string, mixed> { upgrade }
     */
    public function upgrade(string $serverId, array $choice, string $idempotencyKey): array
    {
        $body = [];
        if (isset($choice['planId'])) {
            $body['planId'] = (string) $choice['planId'];
        }
        if (isset($choice['size']) && is_array($choice['size'])) {
            $body['size'] = [
                'vcpu' => (int) ($choice['size']['vcpu'] ?? 0),
                'ramGb' => (int) ($choice['size']['ramGb'] ?? 0),
                'storageGb' => (int) ($choice['size']['storageGb'] ?? 0),
            ];
        }
        return $this->request('POST', '/servers/' . rawurlencode($serverId) . '/upgrade', $body, ['idempotencyKey' => $idempotencyKey]);
    }

    /**
     * A reinstall answer holds the new root password: it never goes to a log.
     *
     * @param mixed $decoded
     */
    private static function redact(string $text, $decoded): string
    {
        $password = is_array($decoded) && isset($decoded['credentials']['password']) && is_string($decoded['credentials']['password'])
            ? $decoded['credentials']['password']
            : '';
        if ($password === '') {
            return $text;
        }
        // As sent, and as JSON may spell it (with or without escaped slashes).
        $forms = [$password];
        foreach ([JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE, 0] as $flags) {
            $forms[] = substr((string) json_encode($password, $flags), 1, -1);
        }
        return str_replace(array_values(array_unique($forms)), '********', $text);
    }

    /**
     * @param mixed $decoded
     * @return mixed
     */
    private static function redactDecoded($decoded)
    {
        if (is_array($decoded) && isset($decoded['credentials']) && is_array($decoded['credentials']) && isset($decoded['credentials']['password'])) {
            $decoded['credentials']['password'] = '********';
        }
        return $decoded;
    }

    /**
     * @param mixed $request
     * @param mixed $processed
     */
    private function log(string $action, $request, string $response, $processed): void
    {
        if ($this->logger === null) {
            return;
        }
        try {
            ($this->logger)($action, $request, $response, $processed);
        } catch (\Throwable $e) {
            // Logging must never break a call.
        }
    }
}
