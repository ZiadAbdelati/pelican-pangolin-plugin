<?php

namespace ZiadAbdelati\PangolinSync\Tests;

use PHPUnit\Framework\TestCase;
use ZiadAbdelati\PangolinSync\Exceptions\PangolinApiException;
use ZiadAbdelati\PangolinSync\Services\HttpTransportInterface;
use ZiadAbdelati\PangolinSync\Services\PangolinApiClient;
use ZiadAbdelati\PangolinSync\Services\PangolinResourceReconciler;

final class PangolinApiAndReconcilerTest extends TestCase
{
    public function test_normalizes_base_url(): void
    {
        $this->assertSame('https://api.example.com/v1', PangolinApiClient::normalizeBaseUrl('https://api.example.com'));
        $this->assertSame('https://api.example.com/v1', PangolinApiClient::normalizeBaseUrl('https://api.example.com/'));
        $this->assertSame('https://api.example.com/v1', PangolinApiClient::normalizeBaseUrl('https://api.example.com/v1'));
        $this->assertSame('https://api.example.com/v1', PangolinApiClient::normalizeBaseUrl('https://api.example.com/v1/'));
    }

    public function test_creates_udp_resource_and_target_for_palworld(): void
    {
        $transport = new FakeTransport([
            ['status' => 201, 'body' => json_encode(['success' => true, 'data' => ['resourceId' => 42]])],
            ['status' => 201, 'body' => json_encode(['success' => true, 'data' => ['targetId' => 99]])],
        ]);

        $client = new PangolinApiClient('https://api.example.com', 'secret-key', $transport);
        $reconciler = new PangolinResourceReconciler($client);

        $state = $reconciler->reconcile(
            current: [
                'tcp_resource_id' => null,
                'tcp_target_id' => null,
                'udp_resource_id' => null,
                'udp_target_id' => null,
            ],
            desired: [
                'org_id' => 'my-org',
                'site_id' => 2,
                'fqdn' => 'palworld.play.example.com',
                'target_ip' => '10.0.0.10',
                'target_port' => 8211,
                'proxy_port' => 8211,
                'protocols' => ['udp'],
            ],
        );

        $this->assertSame([
            'tcp_resource_id' => null,
            'tcp_target_id' => null,
            'udp_resource_id' => 42,
            'udp_target_id' => 99,
            'synced_proxy_port' => 8211,
            'synced_protocols' => 'udp',
        ], $state);

        $this->assertCount(2, $transport->requests);
        $this->assertSame('PUT', $transport->requests[0]['method']);
        $this->assertSame('https://api.example.com/v1/org/my-org/public-resource', $transport->requests[0]['url']);
        $this->assertSame('Bearer secret-key', $transport->requests[0]['headers']['Authorization']);
        $this->assertSame([
            'name' => 'palworld.play.example.com (UDP 8211)',
            'mode' => 'udp',
            'proxyPort' => 8211,
        ], $transport->requests[0]['body']);

        $this->assertSame('PUT', $transport->requests[1]['method']);
        $this->assertSame('https://api.example.com/v1/public-resource/42/target', $transport->requests[1]['url']);
        $this->assertSame([
            'siteId' => 2,
            'ip' => '10.0.0.10',
            'port' => 8211,
            'mode' => 'udp',
            'enabled' => true,
        ], $transport->requests[1]['body']);
    }

    public function test_updates_existing_tcp_and_udp_in_place(): void
    {
        $transport = new FakeTransport([
            ['status' => 200, 'body' => json_encode(['success' => true, 'data' => ['resourceId' => 10]])],
            ['status' => 200, 'body' => json_encode(['success' => true, 'data' => ['targetId' => 100]])],
            ['status' => 200, 'body' => json_encode(['success' => true, 'data' => ['resourceId' => 20]])],
            ['status' => 200, 'body' => json_encode(['success' => true, 'data' => ['targetId' => 200]])],
        ]);

        $reconciler = new PangolinResourceReconciler(
            new PangolinApiClient('https://api.example.com/v1', 'k', $transport),
        );

        $state = $reconciler->reconcile(
            current: [
                'tcp_resource_id' => 10,
                'tcp_target_id' => 100,
                'udp_resource_id' => 20,
                'udp_target_id' => 200,
            ],
            desired: [
                'org_id' => 'org1',
                'site_id' => 5,
                'fqdn' => 'valheim.play.example.com',
                'target_ip' => '10.0.0.22',
                'target_port' => 2456,
                'proxy_port' => 2456,
                'protocols' => ['tcp', 'udp'],
            ],
        );

        $this->assertSame(10, $state['tcp_resource_id']);
        $this->assertSame(100, $state['tcp_target_id']);
        $this->assertSame(20, $state['udp_resource_id']);
        $this->assertSame(200, $state['udp_target_id']);
        $this->assertSame('tcp,udp', $state['synced_protocols']);

        $this->assertSame('POST', $transport->requests[0]['method']);
        $this->assertSame('https://api.example.com/v1/public-resource/10', $transport->requests[0]['url']);
        $this->assertSame('POST', $transport->requests[1]['method']);
        $this->assertSame('https://api.example.com/v1/target/100', $transport->requests[1]['url']);
        $this->assertSame('POST', $transport->requests[2]['method']);
        $this->assertSame('https://api.example.com/v1/public-resource/20', $transport->requests[2]['url']);
        $this->assertSame('POST', $transport->requests[3]['method']);
        $this->assertSame('https://api.example.com/v1/target/200', $transport->requests[3]['url']);
    }

    public function test_deletes_unwanted_protocol_when_egg_tags_narrow(): void
    {
        $transport = new FakeTransport([
            ['status' => 200, 'body' => json_encode(['success' => true, 'data' => null])],
            ['status' => 200, 'body' => json_encode(['success' => true, 'data' => ['resourceId' => 20]])],
            ['status' => 200, 'body' => json_encode(['success' => true, 'data' => ['targetId' => 200]])],
        ]);

        $reconciler = new PangolinResourceReconciler(
            new PangolinApiClient('https://api.example.com', 'k', $transport),
        );

        $state = $reconciler->reconcile(
            current: [
                'tcp_resource_id' => 10,
                'tcp_target_id' => 100,
                'udp_resource_id' => 20,
                'udp_target_id' => 200,
            ],
            desired: [
                'org_id' => 'org1',
                'site_id' => 1,
                'fqdn' => 'palworld.play.example.com',
                'target_ip' => '10.0.0.10',
                'target_port' => 8211,
                'proxy_port' => 8211,
                'protocols' => ['udp'],
            ],
        );

        $this->assertNull($state['tcp_resource_id']);
        $this->assertNull($state['tcp_target_id']);
        $this->assertSame(20, $state['udp_resource_id']);
        $this->assertSame('udp', $state['synced_protocols']);
        $this->assertSame('DELETE', $transport->requests[0]['method']);
        $this->assertSame('https://api.example.com/v1/public-resource/10', $transport->requests[0]['url']);
    }

    public function test_recreates_resource_when_remote_returns_404(): void
    {
        $transport = new FakeTransport([
            ['status' => 404, 'body' => json_encode(['error' => true, 'message' => 'Resource not found'])],
            ['status' => 201, 'body' => json_encode(['success' => true, 'data' => ['resourceId' => 77]])],
            ['status' => 201, 'body' => json_encode(['success' => true, 'data' => ['targetId' => 88]])],
        ]);

        $reconciler = new PangolinResourceReconciler(
            new PangolinApiClient('https://api.example.com', 'k', $transport),
        );

        $state = $reconciler->reconcile(
            current: [
                'tcp_resource_id' => null,
                'tcp_target_id' => null,
                'udp_resource_id' => 20,
                'udp_target_id' => 200,
            ],
            desired: [
                'org_id' => 'org1',
                'site_id' => 1,
                'fqdn' => 'palworld.play.example.com',
                'target_ip' => '10.0.0.10',
                'target_port' => 8211,
                'proxy_port' => 8211,
                'protocols' => ['udp'],
            ],
        );

        $this->assertSame(77, $state['udp_resource_id']);
        $this->assertSame(88, $state['udp_target_id']);
    }

    public function test_rolls_back_orphan_resource_when_target_creation_fails(): void
    {
        $transport = new FakeTransport([
            ['status' => 201, 'body' => json_encode(['success' => true, 'data' => ['resourceId' => 55]])],
            ['status' => 400, 'body' => json_encode(['error' => true, 'message' => 'Site not found'])],
            ['status' => 200, 'body' => json_encode(['success' => true, 'data' => null])],
        ]);

        $reconciler = new PangolinResourceReconciler(
            new PangolinApiClient('https://api.example.com', 'k', $transport),
        );

        try {
            $reconciler->reconcile(
                current: [
                    'tcp_resource_id' => null,
                    'tcp_target_id' => null,
                    'udp_resource_id' => null,
                    'udp_target_id' => null,
                ],
                desired: [
                    'org_id' => 'org1',
                    'site_id' => 999,
                    'fqdn' => 'palworld.play.example.com',
                    'target_ip' => '10.0.0.10',
                    'target_port' => 8211,
                    'proxy_port' => 8211,
                    'protocols' => ['udp'],
                ],
            );
            $this->fail('Expected PangolinApiException to be thrown.');
        } catch (PangolinApiException $e) {
            $this->assertSame(400, $e->getStatusCode());
            $this->assertSame('Site not found', $e->getMessage());
        }

        $this->assertCount(3, $transport->requests);
        $this->assertSame('DELETE', $transport->requests[2]['method']);
        $this->assertSame('https://api.example.com/v1/public-resource/55', $transport->requests[2]['url']);
    }

    public function test_delete_ignores_404(): void
    {
        $transport = new FakeTransport([
            ['status' => 404, 'body' => json_encode(['error' => true, 'message' => 'Not found'])],
            ['status' => 200, 'body' => json_encode(['success' => true, 'data' => null])],
        ]);

        $reconciler = new PangolinResourceReconciler(
            new PangolinApiClient('https://api.example.com', 'k', $transport),
        );

        $reconciler->deleteResources(10, 20);

        $this->assertCount(2, $transport->requests);
        $this->assertSame('DELETE', $transport->requests[0]['method']);
        $this->assertSame('DELETE', $transport->requests[1]['method']);
    }
}

final class FakeTransport implements HttpTransportInterface
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: array<string, mixed>|null}> */
    public array $requests = [];

    /**
     * @param  list<array{status: int, body: string}>  $responses
     */
    public function __construct(private array $responses) {}

    public function send(string $method, string $url, array $headers = [], ?array $jsonBody = null): array
    {
        $this->requests[] = [
            'method' => $method,
            'url' => $url,
            'headers' => $headers,
            'body' => $jsonBody,
        ];

        $next = array_shift($this->responses);

        if ($next === null) {
            throw new \RuntimeException("Unexpected HTTP request: {$method} {$url}");
        }

        return $next;
    }
}
