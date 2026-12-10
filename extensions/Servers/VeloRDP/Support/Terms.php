<?php

namespace Paymenter\Extensions\Servers\VeloRDP\Support;

/**
 * Billing terms, idempotency keys and client labels. Pure functions.
 */
final class Terms
{
    /** VeloRDP sells 1 to 12 months per order or extension. */
    public const MAX_MONTHS = 12;

    /** VeloRDP keeps client labels to 80 characters. */
    public const LABEL_MAX = 80;

    /** Idempotency keys are 1 to 200 printable characters without spaces. */
    public const KEY_MAX = 200;

    /**
     * Months in a billing cycle, from the names WHMCS and Paymenter use.
     * Null for a cycle with no renewal ("Free Account", "One Time").
     */
    public static function monthsForCycle(string $cycle): ?int
    {
        $key = preg_replace('/[^a-z]/', '', strtolower($cycle));
        $map = [
            'monthly' => 1,
            'quarterly' => 3,
            'semiannually' => 6,
            'annually' => 12,
            'yearly' => 12,
            'biennially' => 24,
            'triennially' => 36,
        ];
        return $map[$key] ?? null;
    }

    /** Months in a Paymenter plan ("month" x 3, "year" x 1). Null for days, weeks or unknown units. */
    public static function monthsForUnit(string $unit, int $period): ?int
    {
        if ($period < 1) {
            return null;
        }
        switch (strtolower(trim($unit))) {
            case 'month':
            case 'months':
                return $period;
            case 'year':
            case 'years':
                return $period * 12;
            default:
                return null;
        }
    }

    /** The VeloRDP billingCycle id for a term of 1 to 12 months. */
    public static function cycleIdForMonths(int $months): string
    {
        if ($months < 1 || $months > self::MAX_MONTHS) {
            throw new \InvalidArgumentException('A VeloRDP term is 1 to 12 months.');
        }
        if ($months === 1) {
            return 'monthly';
        }
        if ($months === 3) {
            return 'quarterly';
        }
        if ($months === 12) {
            return 'annually';
        }
        return 'custom-' . $months;
    }

    /**
     * Splits a term into VeloRDP-sized parts: 24 months is [12, 12], 36 is
     * [12, 12, 12], 6 is [6]. The first part is ordered, the rest extended.
     *
     * @return int[]
     */
    public static function split(int $months): array
    {
        if ($months < 1) {
            return [];
        }
        $parts = [];
        while ($months > 0) {
            $part = min(self::MAX_MONTHS, $months);
            $parts[] = $part;
            $months -= $part;
        }
        return $parts;
    }

    /**
     * An Idempotency-Key from its parts: "paymenter-1a2b3c4d-svc-15-create-1".
     * Characters VeloRDP does not accept are replaced; a key that would be
     * too long keeps its start and ends with a hash of the whole, so it stays
     * unique.
     *
     * @param scalar ...$parts
     */
    public static function idempotencyKey(...$parts): string
    {
        $raw = implode('-', array_map(static function ($p): string {
            return (string) $p;
        }, $parts));
        $key = (string) preg_replace('/[^A-Za-z0-9._:-]/', '_', $raw);
        if ($key === '') {
            throw new \InvalidArgumentException('An idempotency key needs at least one part.');
        }
        if (strlen($key) > self::KEY_MAX) {
            $key = substr($key, 0, self::KEY_MAX - 41) . '-' . sha1($raw);
        }
        return $key;
    }

    /** A short, stable id for one billing panel install, from its URL. */
    public static function fingerprint(string $systemUrl): string
    {
        $url = strtolower(rtrim(trim($systemUrl), '/'));
        $url = (string) preg_replace('#^https?://#', '', $url);
        return substr(sha1($url === '' ? 'unknown' : $url), 0, 8);
    }

    /**
     * The client label set on a server: "Paymenter #15 Jane Doe (Acme Ltd)".
     * Starts with "<prefix> #<service id>", so a webhook can find the service
     * again before the server id is known. At most 80 characters.
     */
    public static function clientLabel(string $prefix, int $serviceId, string $who = ''): string
    {
        $prefix = trim($prefix) === '' ? 'Paymenter' : trim($prefix);
        $label = $prefix . ' #' . $serviceId;
        $who = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', $who)));
        if ($who !== '') {
            $label .= ' ' . $who;
        }
        return self::cut($label, self::LABEL_MAX);
    }

    /** The service id in a label made by clientLabel(), or null. */
    public static function serviceIdFromLabel(?string $label, string $prefix): ?int
    {
        if ($label === null || $label === '') {
            return null;
        }
        $prefix = trim($prefix) === '' ? 'Paymenter' : trim($prefix);
        if (preg_match('/^' . preg_quote($prefix, '/') . ' #(\d{1,10})(?:\s|$)/i', $label, $m)) {
            $id = (int) $m[1];
            return $id > 0 ? $id : null;
        }
        return null;
    }

    /** Cuts a string to $max characters (UTF-8 aware when mbstring is there). */
    public static function cut(string $text, int $max): string
    {
        if (function_exists('mb_substr')) {
            return trim(mb_substr($text, 0, $max, 'UTF-8'));
        }
        return trim(substr($text, 0, $max));
    }
}
