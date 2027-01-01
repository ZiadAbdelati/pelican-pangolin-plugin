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
}
