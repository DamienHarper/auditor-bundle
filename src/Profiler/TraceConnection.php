<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Profiler;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/**
 * @internal
 */
final class TraceConnection extends AbstractConnectionMiddleware
{
    public function __construct(Connection $connection, private readonly ChangeRecorder $recorder, private readonly string $connectionName)
    {
        parent::__construct($connection);
    }

    #[\Override]
    public function prepare(string $sql): Statement
    {
        $statement = parent::prepare($sql);

        return null !== WriteStatement::table($sql) ? new TraceStatement($statement, $this->recorder, $this->connectionName, $sql) : $statement;
    }

    #[\Override]
    public function query(string $sql): Result
    {
        $result = parent::query($sql);
        $this->recorder->recordStatement($this->connectionName, $sql);

        return $result;
    }

    #[\Override]
    public function exec(string $sql): int|string
    {
        $result = parent::exec($sql);
        $this->recorder->recordStatement($this->connectionName, $sql);

        return $result;
    }

    #[\Override]
    public function beginTransaction(): void
    {
        parent::beginTransaction();
        $this->recorder->recordBegin($this->connectionName);
    }

    #[\Override]
    public function commit(): void
    {
        try {
            parent::commit();
        } catch (\Throwable $throwable) {
            $this->recorder->recordRollback($this->connectionName);

            throw $throwable;
        }

        $this->recorder->recordCommit($this->connectionName);
    }

    #[\Override]
    public function rollBack(): void
    {
        $this->recorder->recordRollback($this->connectionName);

        parent::rollBack();
    }
}
