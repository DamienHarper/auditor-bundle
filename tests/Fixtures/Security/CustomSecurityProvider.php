<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Fixtures\Security;

/**
 * A security provider set with the "security_provider" option: any callable, it need not implement
 * SecurityProviderInterface.
 */
final class CustomSecurityProvider
{
    /**
     * @return array{string, string}
     */
    public function __invoke(): array
    {
        return ['192.168.1.42', 'custom'];
    }
}
