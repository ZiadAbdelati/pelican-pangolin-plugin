<?php

namespace ZiadAbdelati\PangolinSync\Tests;

use PHPUnit\Framework\TestCase;
use ZiadAbdelati\PangolinSync\Support\EggTagResolver;

final class EggTagResolverTest extends TestCase
{
    public function test_returns_null_when_egg_has_no_matching_tag(): void
    {
        $this->assertNull(EggTagResolver::resolveProtocols([], 'pangolin'));
        $this->assertNull(EggTagResolver::resolveProtocols(null, 'pangolin'));
        $this->assertNull(EggTagResolver::resolveProtocols(['minecraft', 'steam'], 'pangolin'));
        $this->assertFalse(EggTagResolver::matches(['steam', 'palworld'], 'pangolin'));
    }

    public function test_base_tag_uses_default_protocol(): void
    {
        $this->assertSame(['tcp', 'udp'], EggTagResolver::resolveProtocols(['palworld', 'pangolin'], 'pangolin', 'both'));
        $this->assertSame(['udp'], EggTagResolver::resolveProtocols(['Pangolin'], 'pangolin', 'udp'));
        $this->assertSame(['tcp'], EggTagResolver::resolveProtocols(['  PANGOLIN  '], 'pangolin', 'tcp'));
    }

    public function test_explicit_protocol_tags_override_default(): void
    {
        $this->assertSame(['udp'], EggTagResolver::resolveProtocols(['pangolin-udp'], 'pangolin', 'both'));
        $this->assertSame(['tcp'], EggTagResolver::resolveProtocols(['pangolin-tcp'], 'pangolin', 'both'));
        $this->assertSame(['tcp', 'udp'], EggTagResolver::resolveProtocols(['pangolin-tcp', 'pangolin-udp'], 'pangolin', 'udp'));
        $this->assertSame(['tcp', 'udp'], EggTagResolver::resolveProtocols(['pangolin-both'], 'pangolin', 'udp'));
        $this->assertSame(['tcp', 'udp'], EggTagResolver::resolveProtocols(['pangolin-tcp-udp'], 'pangolin', 'tcp'));
        $this->assertSame(['udp'], EggTagResolver::resolveProtocols(['pangolin', 'pangolin-udp'], 'pangolin', 'both'));
    }

    public function test_custom_tag_prefix_is_respected(): void
    {
        $this->assertSame(['udp'], EggTagResolver::resolveProtocols(['tunnel-udp'], 'tunnel', 'both'));
        $this->assertNull(EggTagResolver::resolveProtocols(['pangolin-udp'], 'tunnel', 'both'));
    }

    public function test_empty_base_tag_matches_all_eggs(): void
    {
        $this->assertSame(['udp'], EggTagResolver::resolveProtocols([], '', 'udp'));
        $this->assertSame(['tcp', 'udp'], EggTagResolver::resolveProtocols(null, '', 'both'));
        $this->assertTrue(EggTagResolver::matches(null, ''));
    }

    public function test_formats_and_parses_protocols(): void
    {
        $this->assertSame('UDP', EggTagResolver::formatProtocols(['udp']));
        $this->assertSame('TCP', EggTagResolver::formatProtocols(['tcp']));
        $this->assertSame('TCP + UDP', EggTagResolver::formatProtocols(['udp', 'tcp']));
        $this->assertSame('—', EggTagResolver::formatProtocols([]));

        $this->assertSame(['tcp', 'udp'], EggTagResolver::parseStoredProtocols('udp, tcp'));
        $this->assertSame(['udp'], EggTagResolver::parseStoredProtocols('udp'));
        $this->assertSame([], EggTagResolver::parseStoredProtocols(null));
    }
}
