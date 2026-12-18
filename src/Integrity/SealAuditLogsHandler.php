<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Integrity;

use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\IntegrityManager;
use DH\AuditorBundle\Tests\Integrity\SealAuditLogsHandlerTest;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Seals every chained audit table with a signed checkpoint of its last entry, as "audit:checkpoint" does.
 *
 * A table whose last entry is already sealed is left as it is. Two runs never conflict: the checkpoint of a table
 * is written under the lock of its chain head.
 *
 * @see SealAuditLogsHandlerTest
 */
final readonly class SealAuditLogsHandler
{
    private LoggerInterface $logger;

    public function __construct(
        private DoctrineProvider $provider,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Seals every chained audit table; a table that cannot be sealed is logged and the others are still sealed, then
     * its error is thrown (so that Messenger reports the run as failed).
     *
     * @throws \LogicException when no signing key is configured
     * @throws \Throwable      the first error of a table
     */
    #[AsMessageHandler]
    public function __invoke(SealAuditLogsMessage $message): void
    {
        $manager = new IntegrityManager($this->provider);
        $failure = null;
        foreach (array_keys($manager->getChainedTables()) as $auditTable) {
            try {
                $checkpoint = $manager->seal($auditTable);
            } catch (\LogicException $exception) {
                // the configuration (no signing key): every table would fail the same way
                throw $exception;
            } catch (\Throwable $throwable) {
                $this->logger->error('Audit table "{table}" could not be sealed: {error}', ['table' => $auditTable, 'error' => $throwable->getMessage(), 'exception' => $throwable]);
                $failure ??= $throwable;

                continue;
            }

            if ($checkpoint instanceof Checkpoint) {
                $this->logger->info('Audit table "{table}" sealed up to entry {entry}.', ['table' => $auditTable, 'entry' => $checkpoint->entryId]);
            } else {
                $this->logger->info('Audit table "{table}" already sealed.', ['table' => $auditTable]);
            }
        }

        if ($failure instanceof \Throwable) {
            throw $failure;
        }
    }
}
