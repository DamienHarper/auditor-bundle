<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Security;

use DH\AuditorBundle\Security\IpAnonymizingSecurityProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class IpAnonymizingSecurityProviderTest extends TestCase
{
    #[DataProvider('provideTheClientIpIsAnonymizedCases')]
    public function testTheClientIpIsAnonymized(string $ip, string $expected): void
    {
        $this->assertSame([$expected, 'main'], new IpAnonymizingSecurityProvider(static fn (): array => [$ip, 'main'])());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideTheClientIpIsAnonymizedCases(): iterable
    {
        yield 'IPv4' => ['192.168.1.42', '192.168.1.0'];

        yield 'IPv6' => ['2001:db8:85a3:8d3:1319:8a2e:370:7344', '2001:db8:85a3:8d3::'];

        yield 'IPv4-mapped IPv6' => ['::ffff:192.168.1.42', '::ffff:192.168.1.0'];
    }

    public function testNoClientIpIsKept(): void
    {
        $this->assertSame([null, null], new IpAnonymizingSecurityProvider(static fn (): array => [null, null])());
    }

    public function testAClientAddressThatIsNotAnIpIsKept(): void
    {
        $this->assertSame(['unix:', 'main'], new IpAnonymizingSecurityProvider(static fn (): array => ['unix:', 'main'])());
    }

    public function testAnEmptyResultIsKept(): void
    {
        $this->assertSame([], new IpAnonymizingSecurityProvider(static fn (): array => [])());
    }

    public function testAResultThatIsNotAnArrayIsRefused(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessageIsOrContains('The security provider must return an array [client IP, firewall name], null returned.');

        new IpAnonymizingSecurityProvider(static fn (): null => null)();
    }
}
