<?php

namespace ZiadAbdelati\PangolinSync\Services;

use Throwable;
use ZiadAbdelati\PangolinSync\Exceptions\PangolinApiException;
use ZiadAbdelati\PangolinSync\Support\PangolinEndpoint;

/**
 * Pure-PHP reconciler that brings Pangolin raw TCP/UDP resources and targets
 * into alignment with a Pelican allocation's desired state.
 */
class PangolinResourceReconciler
{
    public function __construct(private readonly PangolinApiClient $client) {}

    /**
     * Reconcile a single allocation's Pangolin resources for the desired protocols.
     *
     * @param  array{
     *     tcp_resource_id: int|null,
     *     tcp_target_id: int|null,
     *     udp_resource_id: int|null,
     *     udp_target_id: int|null,
     * }  $current
     * @param  array{
     *     org_id: string,
     *     site_id: int,
     *     label: string,
     *     target_ip: string,
     *     target_port: int,
     *     proxy_port: int,
     *     protocols: list<'tcp'|'udp'>,
     *     label_ids?: list<int>,
     *     detach_label_ids?: list<int>,
     * }  $desired
     * @return array{
     *     tcp_resource_id: int|null,
     *     tcp_target_id: int|null,
     *     udp_resource_id: int|null,
     *     udp_target_id: int|null,
     *     synced_proxy_port: int,
     *     synced_protocols: string,
     * }
     */
    public function reconcile(array $current, array $desired): array
    {
        $state = [
            'tcp_resource_id' => $current['tcp_resource_id'],
            'tcp_target_id' => $current['tcp_target_id'],
            'udp_resource_id' => $current['udp_resource_id'],
            'udp_target_id' => $current['udp_target_id'],
        ];

        $desiredProtocols = array_values(array_unique($desired['protocols']));
        sort($desiredProtocols);

        $attachLabelIds = PangolinEndpoint::parseLabelIds($desired['label_ids'] ?? []);
        $detachLabelIds = array_values(array_diff(
            PangolinEndpoint::parseLabelIds($desired['detach_label_ids'] ?? []),
            $attachLabelIds,
        ));

        foreach (['tcp', 'udp'] as $protocol) {
            $resourceKey = $protocol . '_resource_id';
            $targetKey = $protocol . '_target_id';

            if (!in_array($protocol, $desiredProtocols, true)) {
                if ($state[$resourceKey] !== null) {
                    $this->client->deleteResource($state[$resourceKey]);
                    $state[$resourceKey] = null;
                    $state[$targetKey] = null;
                }

                continue;
            }

            $resourceName = PangolinEndpoint::buildResourceName(
                $desired['label'],
                $protocol,
                $desired['proxy_port'],
            );

            [$resourceId, $targetId] = $this->syncProtocol(
                protocol: $protocol,
                orgId: $desired['org_id'],
                siteId: $desired['site_id'],
                resourceName: $resourceName,
                proxyPort: $desired['proxy_port'],
                targetIp: $desired['target_ip'],
                targetPort: $desired['target_port'],
                existingResourceId: $state[$resourceKey],
                existingTargetId: $state[$targetKey],
                attachLabelIds: $attachLabelIds,
                detachLabelIds: $detachLabelIds,
            );

            $state[$resourceKey] = $resourceId;
            $state[$targetKey] = $targetId;
        }

        return [
            'tcp_resource_id' => $state['tcp_resource_id'],
            'tcp_target_id' => $state['tcp_target_id'],
            'udp_resource_id' => $state['udp_resource_id'],
            'udp_target_id' => $state['udp_target_id'],
            'synced_proxy_port' => $desired['proxy_port'],
            'synced_protocols' => implode(',', $desiredProtocols),
        ];
    }

    /**
     * Delete any stored TCP/UDP resources from Pangolin.
     */
    public function deleteResources(?int $tcpResourceId, ?int $udpResourceId): void
    {
        $errors = [];

        foreach (['tcp' => $tcpResourceId, 'udp' => $udpResourceId] as $proto => $resourceId) {
            if ($resourceId === null) {
                continue;
            }

            try {
                $this->client->deleteResource($resourceId);
            } catch (Throwable $e) {
                $errors[] = sprintf('%s resource #%d: %s', strtoupper($proto), $resourceId, $e->getMessage());
            }
        }

        if ($errors !== []) {
            throw new PangolinApiException(implode('; ', $errors));
        }
    }

    /**
     * @param  list<int>  $attachLabelIds
     * @param  list<int>  $detachLabelIds
     * @return array{0: int, 1: int} [resourceId, targetId]
     */
    private function syncProtocol(
        string $protocol,
        string $orgId,
        int $siteId,
        string $resourceName,
        int $proxyPort,
        string $targetIp,
        int $targetPort,
        ?int $existingResourceId,
        ?int $existingTargetId,
        array $attachLabelIds,
        array $detachLabelIds,
    ): array {
        $resourceId = $existingResourceId;
        $targetId = $existingTargetId;

        if ($resourceId !== null) {
            try {
                $this->client->updateRawResource($resourceId, [
                    'name' => $resourceName,
                    'proxyPort' => $proxyPort,
                    'enabled' => true,
                ]);
            } catch (PangolinApiException $e) {
                if (!$e->isNotFound()) {
                    throw $e;
                }

                // Resource was removed outside the plugin; recreate it cleanly.
                $resourceId = null;
                $targetId = null;
            }
        }

        if ($resourceId === null) {
            $created = $this->client->createRawResource($orgId, $resourceName, $protocol, $proxyPort);
            $resourceId = isset($created['resourceId']) ? (int) $created['resourceId'] : 0;

            if ($resourceId <= 0) {
                throw new PangolinApiException('Pangolin API did not return a valid resourceId.');
            }

            try {
                $target = $this->client->createTarget(
                    resourceId: $resourceId,
                    siteId: $siteId,
                    ip: $targetIp,
                    port: $targetPort,
                    mode: $protocol,
                    enabled: true,
                );

                $targetId = isset($target['targetId']) ? (int) $target['targetId'] : 0;
                if ($targetId <= 0) {
                    throw new PangolinApiException('Pangolin API did not return a valid targetId.');
                }

                $this->syncLabels($orgId, $resourceId, $attachLabelIds, []);
            } catch (Throwable $e) {
                // Best-effort cleanup so we don't leave a targetless or partially configured orphan behind.
                try {
                    $this->client->deleteResource($resourceId);
                } catch (Throwable) {
                    // Ignore cleanup errors and surface the original failure.
                }

                throw $e;
            }

            return [$resourceId, $targetId];
        }

        if ($targetId !== null) {
            try {
                $this->client->updateTarget(
                    targetId: $targetId,
                    siteId: $siteId,
                    ip: $targetIp,
                    port: $targetPort,
                    mode: $protocol,
                    enabled: true,
                );

                $this->syncLabels($orgId, $resourceId, $attachLabelIds, $detachLabelIds);

                return [$resourceId, $targetId];
            } catch (PangolinApiException $e) {
                if (!$e->isNotFound()) {
                    throw $e;
                }

                // Target was removed outside the plugin; recreate it on the existing resource.
                $targetId = null;
            }
        }

        $target = $this->client->createTarget(
            resourceId: $resourceId,
            siteId: $siteId,
            ip: $targetIp,
            port: $targetPort,
            mode: $protocol,
            enabled: true,
        );

        $targetId = isset($target['targetId']) ? (int) $target['targetId'] : 0;
        if ($targetId <= 0) {
            throw new PangolinApiException('Pangolin API did not return a valid targetId.');
        }

        $this->syncLabels($orgId, $resourceId, $attachLabelIds, $detachLabelIds);

        return [$resourceId, $targetId];
    }

    /**
     * @param  list<int>  $attachLabelIds
     * @param  list<int>  $detachLabelIds
     */
    private function syncLabels(string $orgId, int $resourceId, array $attachLabelIds, array $detachLabelIds): void
    {
        foreach ($attachLabelIds as $labelId) {
            $this->client->attachLabelToResource($orgId, $labelId, $resourceId);
        }

        foreach ($detachLabelIds as $labelId) {
            $this->client->detachLabelFromResource($orgId, $labelId, $resourceId);
        }
    }
}
