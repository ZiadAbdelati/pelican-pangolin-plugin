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

    public static function buildFqdn(string $subdomain, string $domainSuffix): string
    {
        $label = strtolower(trim($subdomain));
        $suffix = ltrim(trim($domainSuffix), '.');

        if ($label === '') {
            return $suffix;
        }

        return $suffix !== '' ? $label . '.' . $suffix : $label;
    }

    public static function buildConnectAddress(string $subdomain, string $domainSuffix, ?int $proxyPort): string
    {
        $fqdn = self::buildFqdn($subdomain, $domainSuffix);

        if ($fqdn === '') {
            return $proxyPort !== null ? (string) $proxyPort : '';
        }

        return $proxyPort !== null ? $fqdn . ':' . $proxyPort : $fqdn;
    }

    public static function buildResourceName(string $fqdn, string $protocol, int $proxyPort): string
    {
        $suffix = sprintf(' (%s %d)', strtoupper($protocol), $proxyPort);
        $base = trim($fqdn);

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
