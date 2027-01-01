<?php

namespace ZiadAbdelati\PangolinSync\Support;

final class EggTagResolver
{
    /**
     * Resolve the Pangolin raw protocols ('tcp' and/or 'udp') enabled for an egg.
     *
     * Returns null when the egg does not match the configured tag (so the
     * server sidebar item should stay hidden).
     *
     * Matching rules (case-insensitive):
     * - Empty $baseTag: every egg matches, using $defaultProtocol.
     * - "<tag>-udp": enables UDP.
     * - "<tag>-tcp": enables TCP.
     * - "<tag>-both", "<tag>-tcp-udp", "<tag>-udp-tcp": enables TCP + UDP.
     * - "<tag>": enables $defaultProtocol ('both' => TCP + UDP, 'udp' => UDP, 'tcp' => TCP).
     *
     * Explicit protocol tags take precedence over the plain base tag.
     *
     * @param  array<int, mixed>|null  $eggTags
     * @return list<'tcp'|'udp'>|null
     */
    public static function resolveProtocols(?array $eggTags, string $baseTag, string $defaultProtocol = 'both'): ?array
    {
        $prefix = self::normalizeTag($baseTag);

        if ($prefix === '') {
            return self::expandDefaultProtocol($defaultProtocol);
        }

        if ($eggTags === null || $eggTags === []) {
            return null;
        }

        $tcp = false;
        $udp = false;
        $hasBase = false;

        foreach ($eggTags as $rawTag) {
            if (!is_string($rawTag)) {
                continue;
            }

            $tag = self::normalizeTag($rawTag);

            if ($tag === '') {
                continue;
            }

            if ($tag === $prefix) {
                $hasBase = true;
            } elseif ($tag === $prefix . '-tcp') {
                $tcp = true;
            } elseif ($tag === $prefix . '-udp') {
                $udp = true;
            } elseif (in_array($tag, [$prefix . '-both', $prefix . '-tcp-udp', $prefix . '-udp-tcp'], true)) {
                $tcp = true;
                $udp = true;
            }
        }

        if ($tcp || $udp) {
            $protocols = [];
            if ($tcp) {
                $protocols[] = 'tcp';
            }
            if ($udp) {
                $protocols[] = 'udp';
            }

            return $protocols;
        }

        if ($hasBase) {
            return self::expandDefaultProtocol($defaultProtocol);
        }

        return null;
    }

    /**
     * @param  array<int, mixed>|null  $eggTags
     */
    public static function matches(?array $eggTags, string $baseTag): bool
    {
        return self::resolveProtocols($eggTags, $baseTag) !== null;
    }

    /**
     * @return list<'tcp'|'udp'>
     */
    public static function expandDefaultProtocol(string $defaultProtocol): array
    {
        return match (strtolower(trim($defaultProtocol))) {
            'tcp' => ['tcp'],
            'udp' => ['udp'],
            default => ['tcp', 'udp'],
        };
    }

    /**
     * @param  list<'tcp'|'udp'>  $protocols
     */
    public static function formatProtocols(array $protocols): string
    {
        $normalized = [];
        foreach ($protocols as $protocol) {
            $upper = strtoupper(trim($protocol));
            if ($upper === 'TCP' || $upper === 'UDP') {
                $normalized[$upper] = $upper;
            }
        }

        if ($normalized === []) {
            return '—';
        }

        ksort($normalized);

        return implode(' + ', array_values($normalized));
    }

    /**
     * @return list<'tcp'|'udp'>
     */
    public static function parseStoredProtocols(?string $csv): array
    {
        if ($csv === null || trim($csv) === '') {
            return [];
        }

        $protocols = [];
        foreach (explode(',', strtolower($csv)) as $part) {
            $part = trim($part);
            if (($part === 'tcp' || $part === 'udp') && !in_array($part, $protocols, true)) {
                $protocols[] = $part;
            }
        }

        sort($protocols);

        return $protocols;
    }

    public static function normalizeTag(string $tag): string
    {
        return strtolower(trim($tag));
    }
}
