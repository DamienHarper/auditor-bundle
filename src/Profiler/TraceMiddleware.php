<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Profiler;

use Doctrine\Bundle\DoctrineBundle\Middleware\ConnectionNameAwareInterface;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;

/**
 * Tells the ChangeRecorder how the database transactions end and which statements write outside of a flush.
 *
 * @internal
 */
final class TraceMiddleware implements ConnectionNameAwareInterface, Middleware
{
    private string $connectionName = 'default';

    public function __construct(private readonly ChangeRecorder $recorder) {}

    public function setConnectionName(string $name): void
    {
        $this->connectionName = $name;
    }

    public function wrap(Driver $driver): Driver
    {
        return new TraceDriver($driver, $this->recorder, $this->connectionName);
    }
}
