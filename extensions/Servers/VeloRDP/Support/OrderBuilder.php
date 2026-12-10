<?php

namespace Paymenter\Extensions\Servers\VeloRDP\Support;

/**
 * Builds the JSON body of POST /orders from the product settings and the
 * options the client picked. Pure: no Paymenter calls, so it is unit tested.
 *
 * Config option environment variables are matched loosely ("dedicatedIpv4",
 * "IPv4", "extra_ipv4" all work), see OPTION_ALIASES.
 */
final class OrderBuilder
{
    /** Same rule as VeloRDP's order check. */
    public const HOSTNAME_PATTERN = '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/';

    /** Whole-number add-ons, per server. */
    public const ADDON_COUNTS = ['dedicatedIpv4', 'extraNvmeGb', 'extraTrafficTb', 'backupSlots', 'extraPortBlocks'];

    /** Yes / no add-ons. */
    public const ADDON_FLAGS = ['managedSupport', 'unmeteredTraffic'];

    /** Loose option name (lower case, letters and digits only) => field. */
    public const OPTION_ALIASES = [
        'os' => 'os',
        'operatingsystem' => 'os',
        'image' => 'os',
        'osimage' => 'os',
        'dedicatedipv4' => 'dedicatedIpv4',
        'ipv4' => 'dedicatedIpv4',
        'extraipv4' => 'dedicatedIpv4',
        'ipv4addresses' => 'dedicatedIpv4',
        'extraipv4addresses' => 'dedicatedIpv4',
        'extraportblocks' => 'extraPortBlocks',
        'portblocks' => 'extraPortBlocks',
        'extraports' => 'extraPortBlocks',
        'ports' => 'extraPortBlocks',
        'extranvmegb' => 'extraNvmeGb',
        'extranvme' => 'extraNvmeGb',
        'extrastorage' => 'extraNvmeGb',
        'extradisk' => 'extraNvmeGb',
        'extratraffictb' => 'extraTrafficTb',
        'extratraffic' => 'extraTrafficTb',
        'backupslots' => 'backupSlots',
        'extrabackupslots' => 'backupSlots',
        'extrabackups' => 'backupSlots',
        'unmeteredtraffic' => 'unmeteredTraffic',
        'unmetered' => 'unmeteredTraffic',
        'unmeteredbandwidth' => 'unmeteredTraffic',
        'managedsupport' => 'managedSupport',
        'vcpu' => 'vcpu',
        'cpu' => 'vcpu',
        'cores' => 'vcpu',
        'ramgb' => 'ramGb',
        'ram' => 'ramGb',
        'memory' => 'ramGb',
        'storagegb' => 'storageGb',
        'storage' => 'storageGb',
        'disk' => 'storageGb',
        'hostname' => 'hostname',
    ];

    /**
     * Maps configurable options to their fields. Unknown names are dropped.
     *
     * @param array<string, mixed> $options name => value
     * @return array<string, mixed> field => value
     */
    public static function normalizeOptions(array $options): array
    {
        $out = [];
        foreach ($options as $name => $value) {
            $name = (string) $name;
            $bar = strpos($name, '|');
            if ($bar !== false) {
                $name = substr($name, 0, $bar);
            }
            $key = (string) preg_replace('/[^a-z0-9]/', '', strtolower($name));
            if (!isset(self::OPTION_ALIASES[$key])) {
                continue;
            }
            if (is_string($value)) {
                $bar = strpos($value, '|');
                if ($bar !== false) {
                    $value = substr($value, 0, $bar);
                }
                $value = trim($value);
            }
            $out[self::OPTION_ALIASES[$key]] = $value;
        }
        return $out;
    }

    /**
     * The order body.
     *
     * @param array{
     *     planId: string,
     *     billingCycle?: string,
     *     os?: string|null,
     *     hostname?: string|null,
     *     clientLabel?: string|null,
     *     custom?: string|array<string, mixed>|null,
     *     options?: array<string, mixed>
     * } $input options: the configurable options (any naming, see OPTION_ALIASES)
     * @return array<string, mixed>
     * @throws \InvalidArgumentException when the plan or a custom size is missing
     */
    public static function build(array $input): array
    {
        $planId = trim((string) ($input['planId'] ?? ''));
        if ($planId === '') {
            throw new \InvalidArgumentException('Choose a VeloRDP plan in the product\'s server settings first.');
        }
        $options = self::normalizeOptions(isset($input['options']) && is_array($input['options']) ? $input['options'] : []);

        $body = ['planId' => $planId];

        $cycle = trim((string) ($input['billingCycle'] ?? ''));
        if ($cycle !== '') {
            $body['billingCycle'] = $cycle;
        }

        $os = isset($options['os']) && is_string($options['os']) && $options['os'] !== '' ? $options['os'] : trim((string) ($input['os'] ?? ''));
        if ($os !== '') {
            $body['os'] = $os;
        }

        $hostname = self::hostname(isset($options['hostname']) && is_string($options['hostname']) ? $options['hostname'] : (string) ($input['hostname'] ?? ''));
        if ($hostname !== null) {
            $body['hostname'] = $hostname;
        }

        if (self::isCustomPlan($planId)) {
            $size = self::size($input['custom'] ?? null, $options);
            if ($size === null) {
                throw new \InvalidArgumentException('Plan ' . $planId . ' is a custom build: set its vCPU, RAM (GB) and storage (GB) in the product\'s server settings ("2,4,50"), or as config options with the environment variables vcpu, ramGb and storageGb.');
            }
            $body['custom'] = $size;
        }

        $addons = [];
        foreach (self::ADDON_COUNTS as $field) {
            if (isset($options[$field])) {
                $n = self::count($options[$field]);
                if ($n > 0) {
                    $addons[$field] = $n;
                }
            }
        }
        foreach (self::ADDON_FLAGS as $field) {
            if (isset($options[$field]) && self::flag($options[$field])) {
                $addons[$field] = true;
            }
        }
        if ($addons) {
            $body['addons'] = $addons;
        }

        $label = isset($input['clientLabel']) ? Terms::cut((string) $input['clientLabel'], Terms::LABEL_MAX) : '';
        if ($label !== '') {
            $body['clientLabel'] = $label;
        }

        return $body;
    }

    /** "kvm-custom", "lxc-custom"...: a slider-built plan that needs a size. */
    public static function isCustomPlan(string $planId): bool
    {
        return (bool) preg_match('/-custom$/', $planId);
    }

    /**
     * A custom size from "2,4,50" (vCPU, RAM GB, storage GB) or an array,
     * with configurable options vcpu / ramGb / storageGb taking precedence.
     *
     * @param mixed $custom
     * @param array<string, mixed> $options normalized options
     * @return array{vcpu: int, ramGb: int, storageGb: int}|null
     */
    public static function size($custom, array $options = []): ?array
    {
        $size = ['vcpu' => 0, 'ramGb' => 0, 'storageGb' => 0];
        if (is_string($custom) && trim($custom) !== '') {
            $parts = array_map('trim', explode(',', $custom));
            $size['vcpu'] = self::count($parts[0]);
            $size['ramGb'] = self::count($parts[1] ?? 0);
            $size['storageGb'] = self::count($parts[2] ?? 0);
        } elseif (is_array($custom)) {
            foreach (array_keys($size) as $field) {
                $size[$field] = self::count($custom[$field] ?? 0);
            }
        }
        foreach (array_keys($size) as $field) {
            if (isset($options[$field]) && self::count($options[$field]) > 0) {
                $size[$field] = self::count($options[$field]);
            }
        }
        return $size['vcpu'] > 0 && $size['ramGb'] > 0 && $size['storageGb'] > 0 ? $size : null;
    }

    /** A hostname VeloRDP accepts, or null (VeloRDP then makes one up). */
    public static function hostname(string $value): ?string
    {
        $value = strtolower(trim($value));
        if ($value === '' || strlen($value) > 128 || !preg_match(self::HOSTNAME_PATTERN, $value)) {
            return null;
        }
        return $value;
    }

    /** @param mixed $value */
    public static function count($value): int
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        if (is_int($value)) {
            return max(0, $value);
        }
        if (is_float($value)) {
            return max(0, (int) floor($value));
        }
        if (is_string($value) && preg_match('/^\s*(\d{1,7})/', $value, $m)) {
            return (int) $m[1];
        }
        return 0;
    }

    /** @param mixed $value */
    public static function flag($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return $value > 0;
        }
        return in_array(strtolower(trim((string) $value)), ['1', 'on', 'yes', 'true', 'y'], true);
    }
}
