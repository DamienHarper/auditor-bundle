<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Profiler;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

/**
 * @internal
 */
final class TraceDriver extends AbstractDriverMiddleware
{
    public function __construct(Driver $driver, private readonly ChangeRecorder $recorder, private readonly string $connectionName)
    {
        parent::__construct($driver);
    }

    #[\Override]
    public function connect(#[\SensitiveParameter] array $params): TraceConnection
    {
        return new TraceConnection(parent::connect($params), $this->recorder, $this->connectionName);
    }
}
