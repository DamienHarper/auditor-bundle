<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Integrity;

use DH\Auditor\Exception\CheckpointDispatchException;
use DH\Auditor\Integrity\Anchor\NdjsonCheckpointLog;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointSigner;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\IntegrityManager;
use DH\AuditorBundle\Tests\Integrity\SealAuditLogsHandlerTest;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Seals every chained audit table with a signed checkpoint of its last entry, then timestamps its checkpoints, as
 * "audit:checkpoint" does. With "anchor.path", the checkpoints missing from the anchored copy (a publication that
 * failed) are then appended to it.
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
        private ?NdjsonCheckpointLog $anchor = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Seals every chained audit table; a table that cannot be sealed is logged, its earlier checkpoints are still
     * timestamped and anchored and the others are still sealed, then its error is thrown (so that Messenger reports
     * the run as failed).
     *
     * @throws \LogicException when no signing key is configured
     * @throws \Throwable      the first error of a table
     */
    #[AsMessageHandler]
    public function __invoke(SealAuditLogsMessage $message): void
    {
        // without signing key, every table would fail the same way
        $configuration = $this->provider->getConfiguration();
        $signer = $configuration instanceof Configuration ? $configuration->getCheckpointSigner() : null;
        if (!$signer instanceof CheckpointSigner || !$signer->canSign()) {
            throw new \LogicException('Sealing an audit table needs the "integrity.signing_key" option: an unsigned seal proves nothing.');
        }

        $manager = new IntegrityManager($this->provider);
        $failure = null;
        foreach (array_keys($manager->getChainedTables()) as $auditTable) {
            try {
                $checkpoint = $manager->seal($auditTable);
            } catch (CheckpointDispatchException $checkpointDispatchException) {
                // sealed: only its publication failed
                $this->logger->error('Audit table "{table}" sealed up to entry {entry}, but a listener of CheckpointCreatedEvent failed: {error}', ['table' => $auditTable, 'entry' => $checkpointDispatchException->checkpoint->entryId, 'checkpoint' => $checkpointDispatchException->checkpoint->id, 'error' => $checkpointDispatchException->getPrevious()?->getMessage(), 'exception' => $checkpointDispatchException]);
                $failure ??= $checkpointDispatchException;
                $checkpoint = false;
            } catch (\Throwable $throwable) {
                $this->logger->error('Audit table "{table}" could not be sealed: {error}', ['table' => $auditTable, 'error' => $throwable->getMessage(), 'exception' => $throwable]);
                $failure ??= $throwable;
                // its earlier checkpoints are still timestamped and anchored
                $checkpoint = false;
            }

            if ($checkpoint instanceof Checkpoint) {
                $this->logger->info('Audit table "{table}" sealed up to entry {entry}.', ['table' => $auditTable, 'entry' => $checkpoint->entryId]);
            } elseif (null === $checkpoint) {
                $this->logger->info('Audit table "{table}" already sealed.', ['table' => $auditTable]);
            }

            // every table is timestamped, whatever failed before (its publication included)
            $timestampFailure = $this->timestamp($manager, $auditTable);
            $failure ??= $timestampFailure;
            $anchorFailure = $this->anchor($manager, $auditTable);
            $failure ??= $anchorFailure;
        }

        if ($failure instanceof \Throwable) {
            throw $failure;
        }
    }

    /**
     * Appends the checkpoints of the table missing from the anchored copy (a publication that failed, in this run or an
     * earlier one); returns the failure. A copy that does not exist is not written again from the database, whose
     * checkpoints may have been deleted too: a warning is logged.
     */
    private function anchor(IntegrityManager $manager, string $auditTable): ?\Throwable
    {
        if (!$this->anchor instanceof NdjsonCheckpointLog) {
            return null;
        }

        try {
            // a table never sealed (its seal failed) has nothing to anchor
            $checkpoints = $manager->getCheckpoints($auditTable);
            if ([] === $checkpoints) {
                return null;
            }

            if (!$this->anchor->exists()) {
                $this->logger->warning('The anchored copy of the checkpoints does not exist, although audit table "{table}" has checkpoints: create it empty to append them, unless it was deleted.', ['table' => $auditTable]);

                return null;
            }

            $published = $this->anchor->publishMissing($checkpoints);
        } catch (\Throwable $throwable) {
            $this->logger->error('The checkpoints of audit table "{table}" could not be appended to the anchored copy: {error}', ['table' => $auditTable, 'error' => $throwable->getMessage(), 'exception' => $throwable]);

            return $throwable;
        }

        if ([] !== $published) {
            $this->logger->warning('{count} checkpoint(s) of audit table "{table}" missing from the anchored copy appended to it.', ['table' => $auditTable, 'count' => \count($published), 'checkpoints' => \array_map(static fn (Checkpoint $checkpoint): ?int => $checkpoint->id, $published)]);
        }

        return null;
    }

    /**
     * Timestamps the checkpoints of the table that an authority has not timestamped yet (this one, and those an
     * earlier run could not timestamp); returns the first failure.
     */
    private function timestamp(IntegrityManager $manager, string $auditTable): ?\Throwable
    {
        try {
            [$timestamped, $failures] = $manager->timestamp($auditTable);
        } catch (\Throwable $throwable) {
            $this->logger->error('The checkpoints of audit table "{table}" could not be timestamped: {error}', ['table' => $auditTable, 'error' => $throwable->getMessage(), 'exception' => $throwable]);

            return $throwable;
        }

        if ([] !== $timestamped) {
            $this->logger->info('{count} checkpoint(s) of audit table "{table}" timestamped.', ['table' => $auditTable, 'count' => \count($timestamped)]);
        }

        foreach ($failures as $timestampFailure) {
            $this->logger->error('The checkpoints of audit table "{table}" could not all be timestamped: {error}', ['table' => $auditTable, 'error' => $timestampFailure->getMessage(), 'exception' => $timestampFailure]);
        }

        return $failures[0] ?? null;
    }
}
