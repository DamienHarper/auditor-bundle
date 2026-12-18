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
     * @throws \LogicException when no signing key is configured
     */
    #[AsMessageHandler]
    public function __invoke(SealAuditLogsMessage $message): void
    {
        $manager = new IntegrityManager($this->provider);
        foreach (array_keys($manager->getChainedTables()) as $auditTable) {
            $checkpoint = $manager->seal($auditTable);
            if ($checkpoint instanceof Checkpoint) {
                $this->logger->info('Audit table "{table}" sealed up to entry {entry}.', ['table' => $auditTable, 'entry' => $checkpoint->entryId]);
            } else {
                $this->logger->info('Audit table "{table}" already sealed.', ['table' => $auditTable]);
            }
        }
    }
}
