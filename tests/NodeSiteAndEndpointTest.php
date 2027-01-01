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

        $repeater = NodeSiteResolver::toRepeaterState('3:8,1:4');
        $this->assertSame([
            ['node_id' => '1', 'site_id' => '4'],
            ['node_id' => '3', 'site_id' => '8'],
        ], $repeater);
        $this->assertSame('1:4,3:8', NodeSiteResolver::serializeMap($repeater));
    }

    public function test_formats_pangolin_site_options_for_dropdown(): void
    {
        $options = PangolinEndpoint::formatSiteOptions([
            ['siteId' => 1, 'name' => 'Homelab', 'niceId' => 'homelab-site', 'online' => true],
            ['siteId' => 2, 'name' => 'game-node', 'niceId' => 'game-node', 'online' => false],
            ['siteId' => 3, 'name' => '', 'niceId' => 'edge-local'],
            ['siteId' => 0, 'name' => 'Invalid'],
        ]);

        $this->assertSame([
            '1' => 'Homelab (homelab-site, #1, online)',
            '2' => 'game-node (#2, offline)',
            '3' => 'edge-local (#3)',
        ], $options);
    }

    public function test_formats_and_parses_pangolin_labels(): void
    {
        $options = PangolinEndpoint::formatLabelOptions([
            ['labelId' => 5, 'name' => 'pelican', 'color' => '#3b82f6'],
            ['labelId' => 9, 'name' => ''],
            ['labelId' => 0, 'name' => 'invalid'],
        ]);

        $this->assertSame([
            '5' => 'pelican (#5)',
            '9' => 'Label #9',
        ], $options);

        $this->assertSame([2, 5, 9], PangolinEndpoint::parseLabelIds('9, 2; 5, 2, bad, 0'));
        $this->assertSame([3, 7], PangolinEndpoint::parseLabelIds(['7', 3, '3', '']));
        $this->assertSame('3,7', PangolinEndpoint::serializeLabelIds(['7', '3', 'invalid']));
        $this->assertSame('', PangolinEndpoint::serializeLabelIds([]));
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

    public function test_normalizes_domain_and_builds_connect_address_and_resource_name(): void
    {
        $this->assertSame('play.example.com', PangolinEndpoint::normalizeDomain('.Play.Example.com.'));
        $this->assertSame('play.example.com', PangolinEndpoint::normalizeDomain('https://play.example.com/path'));
        $this->assertSame('play.example.com:8211', PangolinEndpoint::buildConnectAddress('play.example.com', 8211));
        $this->assertSame(':8211', PangolinEndpoint::buildConnectAddress('', 8211));
        $this->assertSame('Palworld Survival (UDP 8211)', PangolinEndpoint::buildResourceName('Palworld Survival', 'udp', 8211));

        $longName = str_repeat('a', 300);
        $name = PangolinEndpoint::buildResourceName($longName, 'tcp', 25565);
        $this->assertLessThanOrEqual(255, strlen($name));
        $this->assertStringEndsWith(' (TCP 25565)', $name);
    }
}
