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
}
