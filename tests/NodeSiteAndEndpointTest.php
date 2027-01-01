<?php

namespace ZiadAbdelati\PangolinSync\Tests;

use PHPUnit\Framework\TestCase;
use ZiadAbdelati\PangolinSync\Support\NodeSiteResolver;
use ZiadAbdelati\PangolinSync\Support\PangolinEndpoint;

final class NodeSiteAndEndpointTest extends TestCase
{
    public function test_parses_and_serializes_node_site_map(): void
    {
        $parsed = NodeSiteResolver::parseMap('3:8, 1:4; invalid, 2=7, 0:5');

        $this->assertSame([1 => 4, 2 => 7, 3 => 8], $parsed);
        $this->assertSame('1:4,2:7,3:8', NodeSiteResolver::serializeMap($parsed));
        $this->assertSame(['1' => '4', '2' => '7', '3' => '8'], NodeSiteResolver::toFormState('3:8,1:4,2:7'));
    }

    public function test_resolves_node_override_or_default_site(): void
    {
        $this->assertSame(8, NodeSiteResolver::resolve(3, 1, '3:8,2:5'));
        $this->assertSame(1, NodeSiteResolver::resolve(99, 1, '3:8,2:5'));
        $this->assertNull(NodeSiteResolver::resolve(99, null, '3:8'));
        $this->assertSame(5, NodeSiteResolver::resolve(2, null, ['2' => '5']));
    }

    public function test_validates_allocations(): void
    {
        $this->assertTrue(PangolinEndpoint::isValidAllocation('10.0.0.10', 8211));
        $this->assertTrue(PangolinEndpoint::isValidAllocation('fd00::10', 8211));

        $this->assertFalse(PangolinEndpoint::isValidAllocation('0.0.0.0', 8211));
        $this->assertFalse(PangolinEndpoint::isValidAllocation('::', 8211));
        $this->assertFalse(PangolinEndpoint::isValidAllocation('', 8211));
        $this->assertFalse(PangolinEndpoint::isValidAllocation('10.0.0.10', 0));
        $this->assertFalse(PangolinEndpoint::isValidAllocation('10.0.0.10', 70000));
        $this->assertFalse(PangolinEndpoint::isValidAllocation('10.0.0.10', null));
    }

    public function test_builds_fqdn_connect_address_and_resource_name(): void
    {
        $this->assertSame('palworld.play.example.com', PangolinEndpoint::buildFqdn('PalWorld', '.play.example.com'));
        $this->assertSame('palworld.play.example.com', PangolinEndpoint::buildFqdn('palworld', 'play.example.com'));
        $this->assertSame('palworld.play.example.com:8211', PangolinEndpoint::buildConnectAddress('palworld', '.play.example.com', 8211));
        $this->assertSame('palworld.play.example.com (UDP 8211)', PangolinEndpoint::buildResourceName('palworld.play.example.com', 'udp', 8211));

        $longHost = str_repeat('a', 300);
        $name = PangolinEndpoint::buildResourceName($longHost, 'tcp', 25565);
        $this->assertLessThanOrEqual(255, strlen($name));
        $this->assertStringEndsWith(' (TCP 25565)', $name);
    }
}
