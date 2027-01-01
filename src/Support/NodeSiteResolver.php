<?php

namespace ZiadAbdelati\PangolinSync\Support;

final class NodeSiteResolver
{
    /**
     * Parse a node-to-site map from an env string ("2:5,3:8"), an associative
     * array (['2' => '5']), or a Filament Repeater list
     * ([['node_id' => '2', 'site_id' => '5']]).
     *
     * @param  string|array<int|string, mixed>|null  $raw
     * @return array<int, int> map of Pelican node_id => Pangolin siteId
     */
    public static function parseMap(string|array|null $raw): array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }

        $result = [];

        if (is_array($raw)) {
            foreach ($raw as $key => $value) {
                if (is_array($value)) {
                    $n = self::toPositiveInt($value['node_id'] ?? null);
                    $s = self::toPositiveInt($value['site_id'] ?? null);
                } else {
                    $n = self::toPositiveInt($key);
                    $s = self::toPositiveInt($value);
                }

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
     * @param  array<int|string, mixed>  $map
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
     * Convert a parsed map to string keys/values for KeyValue forms.
     *
     * @param  string|array<int|string, mixed>|null  $raw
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
     * Convert a parsed map to Filament Repeater rows.
     *
     * @param  string|array<int|string, mixed>|null  $raw
     * @return list<array{node_id: string, site_id: string}>
     */
    public static function toRepeaterState(string|array|null $raw): array
    {
        $rows = [];

        foreach (self::parseMap($raw) as $nodeId => $siteId) {
            $rows[] = [
                'node_id' => (string) $nodeId,
                'site_id' => (string) $siteId,
            ];
        }

        return $rows;
    }

    /**
     * Resolve the Pangolin siteId for a given Pelican node, falling back to the
     * global default siteId.
     *
     * @param  string|array<int|string, mixed>|null  $nodeSiteMap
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
