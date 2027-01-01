<?php

namespace ZiadAbdelati\PangolinSync\Support;

final class PangolinEndpoint
{
    public static function isValidAllocation(?string $ip, ?int $port): bool
    {
        $cleanIp = trim((string) $ip);

        if ($cleanIp === '' || $cleanIp === '0.0.0.0' || $cleanIp === '::') {
            return false;
        }

        return $port !== null && $port >= 1 && $port <= 65535;
    }

    public static function normalizeDomain(string $domain): string
    {
        $clean = strtolower(trim($domain));
        $clean = preg_replace('#^https?://#', '', $clean) ?? $clean;
        $clean = explode('/', $clean, 2)[0];

        return trim($clean, ". \t\n\r\0\x0B");
    }

    public static function buildConnectAddress(string $domain, ?int $port): string
    {
        $host = self::normalizeDomain($domain);

        if ($host === '') {
            return $port !== null ? ':' . $port : '';
        }

        return $port !== null ? $host . ':' . $port : $host;
    }

    public static function buildResourceName(string $label, string $protocol, int $proxyPort): string
    {
        $suffix = sprintf(' (%s %d)', strtoupper($protocol), $proxyPort);
        $base = trim($label);

        if ($base === '') {
            $base = 'pelican-server';
        }

        $maxBaseLen = 255 - strlen($suffix);

        if (strlen($base) > $maxBaseLen) {
            $base = substr($base, 0, max(1, $maxBaseLen));
        }

        return $base . $suffix;
    }

    /**
     * Format Pangolin `/v1/org/{orgId}/sites` items as Select options keyed by
     * stringified numeric `siteId`.
     *
     * @param  list<array<string, mixed>>  $sites
     * @return array<string, string>
     */
    public static function formatSiteOptions(array $sites): array
    {
        $options = [];

        foreach ($sites as $site) {
            $siteId = isset($site['siteId']) ? (int) $site['siteId'] : 0;
            if ($siteId <= 0) {
                continue;
            }

            $name = trim((string) ($site['name'] ?? ''));
            $niceId = trim((string) ($site['niceId'] ?? ''));
            $label = $name !== '' ? $name : ($niceId !== '' ? $niceId : "Site #{$siteId}");

            $meta = [];
            if ($niceId !== '' && strcasecmp($niceId, $label) !== 0) {
                $meta[] = $niceId;
            }
            $meta[] = '#' . $siteId;

            if (array_key_exists('online', $site) && is_bool($site['online'])) {
                $meta[] = $site['online'] ? 'online' : 'offline';
            }

            $options[(string) $siteId] = sprintf('%s (%s)', $label, implode(', ', $meta));
        }

        return $options;
    }

    /**
     * Format Pangolin `/v1/org/{orgId}/labels` items as Select options keyed by
     * stringified numeric `labelId`.
     *
     * @param  list<array<string, mixed>>  $labels
     * @return array<string, string>
     */
    public static function formatLabelOptions(array $labels): array
    {
        $options = [];

        foreach ($labels as $label) {
            $labelId = isset($label['labelId']) ? (int) $label['labelId'] : 0;
            if ($labelId <= 0) {
                continue;
            }

            $name = trim((string) ($label['name'] ?? ''));
            $options[(string) $labelId] = $name !== ''
                ? sprintf('%s (#%d)', $name, $labelId)
                : 'Label #' . $labelId;
        }

        return $options;
    }

    /**
     * Parse configured Pangolin label IDs from a comma-separated string or array.
     *
     * @return list<int>
     */
    public static function parseLabelIds(mixed $raw): array
    {
        $items = [];

        if (is_array($raw)) {
            $items = $raw;
        } elseif (is_string($raw) && trim($raw) !== '') {
            $items = preg_split('/[\s,;]+/', trim($raw)) ?: [];
        }

        $ids = [];

        foreach ($items as $item) {
            if (!is_int($item) && !(is_string($item) && ctype_digit(trim($item)))) {
                continue;
            }

            $id = (int) trim((string) $item);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        ksort($ids);

        return array_values($ids);
    }

    /**
     * Serialize Pangolin label IDs to a compact env-friendly CSV string.
     */
    public static function serializeLabelIds(mixed $raw): string
    {
        return implode(',', array_map('strval', self::parseLabelIds($raw)));
    }
}
