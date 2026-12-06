<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Security;

use DH\AuditorBundle\Security\SecurityProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Small]
final class SecurityProviderTest extends TestCase
{
    public function testTheClientIpIsRecorded(): void
    {
        $requestStack = new RequestStack([Request::create('/', server: ['REMOTE_ADDR' => '192.168.1.42'])]);

        $this->assertSame(['192.168.1.42', null], new SecurityProvider($requestStack, $this->firewallMap())());
    }

    public function testNoRequestGivesNoIp(): void
    {
        $this->assertSame([null, null], new SecurityProvider(new RequestStack(), $this->firewallMap())());
    }

    private function firewallMap(): FirewallMap
    {
        return new FirewallMap(new Container(), []);
    }
}
