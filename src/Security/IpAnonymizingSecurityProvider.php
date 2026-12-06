<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Security;

use DH\Auditor\Security\SecurityProviderInterface;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Wraps the configured security provider, built-in or custom, when "anonymize_ip" is on: the client IP it returns is
 * recorded through IpUtils::anonymize(). A client address that is not an IP (e.g. "unix:" behind a socket) is kept as
 * it is, since IpUtils::anonymize() cannot parse it.
 */
final readonly class IpAnonymizingSecurityProvider implements SecurityProviderInterface
{
    private \Closure $securityProvider;

    public function __construct(callable $securityProvider)
    {
        $this->securityProvider = $securityProvider(...);
    }

    public function __invoke(): array
    {
        $security = ($this->securityProvider)();
        if (!\is_array($security)) {
            throw new \UnexpectedValueException(\sprintf('The security provider must return an array [client IP, firewall name], %s returned.', get_debug_type($security)));
        }

        $clientIp = filter_var($security[0] ?? null, FILTER_VALIDATE_IP);
        if (false !== $clientIp) {
            $security[0] = IpUtils::anonymize($clientIp);
        }

        return $security;
    }
}
