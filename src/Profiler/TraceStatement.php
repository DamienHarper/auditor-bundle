<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Profiler;

use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/**
 * @internal
 */
final class TraceStatement extends AbstractStatementMiddleware
{
    public function __construct(Statement $statement, private readonly ChangeRecorder $recorder, private readonly string $connectionName, private readonly string $sql)
    {
        parent::__construct($statement);
    }

    #[\Override]
    public function execute(): Result
    {
        $result = parent::execute();
        $this->recorder->recordStatement($this->connectionName, $this->sql);

        return $result;
    }
}
