<?php

namespace ZiadAbdelati\PangolinSync\Support;

final class NodeSiteResolver
{
    /**
     * Parse a node-to-site map from either an env string ("2:5,3:8") or an
     * associative array (as produced by Filament's KeyValue form component).
     *
     * @param  string|array<int|string, int|string>|null  $raw
     * @return array<int, int> map of Pelican node_id => Pangolin siteId
     */
    public static function parseMap(string|array|null $raw): array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }

        $result = [];

        if (is_array($raw)) {
            foreach ($raw as $nodeId => $siteId) {
                $n = self::toPositiveInt($nodeId);
                $s = self::toPositiveInt($siteId);
                if ($n !== null && $s !== null) {
                    $result[$n] = $s;
                }
            }

            ksort($result);

            return $result;
        }

        foreach (preg_split('/[\s,;]+/', trim($raw)) ?: [] as $entry) {
            if ($entry === '') {
                continue;
            }

            $parts = preg_split('/[:=]/', $entry, 2);
            if ($parts === false || count($parts) !== 2) {
                continue;
            }

            $n = self::toPositiveInt($parts[0]);
            $s = self::toPositiveInt($parts[1]);
            if ($n !== null && $s !== null) {
                $result[$n] = $s;
            }
        }

        ksort($result);

        return $result;
    }

    /**
     * Serialize a node-to-site map into a compact .env-friendly string ("2:5,3:8").
     *
     * @param  array<int|string, int|string>  $map
     */
    public static function serializeMap(array $map): string
    {
        $parsed = self::parseMap($map);
        $pairs = [];

        foreach ($parsed as $nodeId => $siteId) {
            $pairs[] = $nodeId . ':' . $siteId;
        }

        return implode(',', $pairs);
    }

    /**
     * Convert a parsed map to string keys/values for Filament's KeyValue component.
     *
     * @param  string|array<int|string, int|string>|null  $raw
     * @return array<string, string>
     */
    public static function toFormState(string|array|null $raw): array
    {
        $state = [];

        foreach (self::parseMap($raw) as $nodeId => $siteId) {
            $state[(string) $nodeId] = (string) $siteId;
        }

        return $state;
    }

    /**
     * Resolve the Pangolin siteId for a given Pelican node, falling back to the
     * global default siteId.
     *
     * @param  string|array<int|string, int|string>|null  $nodeSiteMap
     */
    public static function resolve(?int $nodeId, ?int $defaultSiteId, string|array|null $nodeSiteMap = null): ?int
    {
        $overrides = self::parseMap($nodeSiteMap);

        if ($nodeId !== null && isset($overrides[$nodeId])) {
            return $overrides[$nodeId];
        }

        return ($defaultSiteId !== null && $defaultSiteId > 0) ? $defaultSiteId : null;
    }

    private static function toPositiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '' || !ctype_digit($trimmed)) {
            return null;
        }

        $int = (int) $trimmed;

        return $int > 0 ? $int : null;
    }
}
