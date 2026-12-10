<?php

namespace Paymenter\Extensions\Servers\VeloRDP\Support;

/**
 * Checks VeloRDP webhook signatures.
 *
 * VeloRDP signs every delivery with the channel's secret ("whsec_..."):
 *
 *   X-VeloRDP-Timestamp: <unix seconds>
 *   X-VeloRDP-Signature: sha256=<hex HMAC-SHA256 of "<timestamp>.<raw body>">
 *
 * A delivery is accepted when the HMAC matches (compared in constant time)
 * and the timestamp is at most five minutes away from now.
 */
final class WebhookVerifier
{
    public const TOLERANCE_SECONDS = 300;

    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    public static function verify(string $secret, string $signature, string $timestamp, string $body, ?int $now = null, int $tolerance = self::TOLERANCE_SECONDS): bool
    {
        $secret = trim($secret);
        $signature = trim($signature);
        $timestamp = trim($timestamp);
        if ($secret === '' || $signature === '' || !preg_match('/^\d{1,12}$/', $timestamp)) {
            return false;
        }
        $ts = (int) $timestamp;
        $now = $now ?? time();
        if (abs($now - $ts) > $tolerance) {
            return false;
        }
        if (strncmp($signature, 'sha256=', 7) !== 0) {
            return false;
        }
        return hash_equals(self::sign($secret, $ts, $body), strtolower($signature));
    }

    /**
     * Tries each secret (one per VeloRDP server set up in Paymenter).
     *
     * @param string[] $secrets
     */
    public static function verifyAny(array $secrets, string $signature, string $timestamp, string $body, ?int $now = null): bool
    {
        foreach ($secrets as $secret) {
            if (self::verify((string) $secret, $signature, $timestamp, $body, $now)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The event in a body: { id, type, created_at, data }, or null.
     *
     * @return array{id: string, type: string, created_at: string, data: array<string, mixed>}|null
     */
    public static function parse(string $body): ?array
    {
        $event = json_decode($body, true);
        if (!is_array($event) || !isset($event['id'], $event['type']) || !is_string($event['id']) || !is_string($event['type'])) {
            return null;
        }
        return [
            'id' => $event['id'],
            'type' => $event['type'],
            'created_at' => isset($event['created_at']) && is_string($event['created_at']) ? $event['created_at'] : '',
            'data' => isset($event['data']) && is_array($event['data']) ? $event['data'] : [],
        ];
    }
}
