<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Integrity;

use DH\Auditor\Event\ChainVerifiedEvent;
use DH\Auditor\Integrity\Anchor\NdjsonCheckpointLog;
use DH\Auditor\Integrity\IntegrityReport;
use DH\Auditor\Integrity\VerificationRecord;
use DH\Auditor\Integrity\Violation;
use DH\Auditor\Integrity\ViolationKind;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\IntegrityManager;
use DH\AuditorBundle\Tests\Integrity\VerifyAuditLogsHandlerTest;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Verifies every chained audit table, as "audit:verify" does, records each result (a verification record, signed
 * with the signing key; unless "verify.record" is off) and dispatches a ChainVerifiedEvent per table, with its record.
 *
 * A table found valid is logged at the "info" level, one with a violation at the "error" level: listen to
 * ChainVerifiedEvent to alert (a message, a ticket, a page). With "anchor.path", the checkpoints are compared with
 * the anchored copy.
 *
 * @see VerifyAuditLogsHandlerTest
 */
final readonly class VerifyAuditLogsHandler
{
    /**
     * Violations given in the context of the log message of a table.
     */
    public const int LOGGED_FINDINGS = 10;

    private LoggerInterface $logger;

    public function __construct(
        private DoctrineProvider $provider,
        private EventDispatcherInterface $dispatcher,
        private bool $fromLastSeal = false,
        private ?NdjsonCheckpointLog $anchor = null,
        ?LoggerInterface $logger = null,
        private bool $record = true,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Verifies every chained audit table; a table that cannot be verified is logged and the others are still verified,
     * then its error is thrown (so that Messenger reports the run as failed). A violation is not an error of the run:
     * it is logged and dispatched. A record that cannot be stored is an error of the run too.
     *
     * An anchored copy that cannot be read, or that does not exist although a table has checkpoints, is a violation of
     * each table verified without it (anchor_unavailable).
     *
     * @throws \Throwable the first error of a table
     */
    #[AsMessageHandler]
    public function __invoke(VerifyAuditLogsMessage $message): void
    {
        // a copy that cannot be read does not stop the verification: the tables are verified without it, and each
        // report says so
        $anchored = null;
        $unreadable = false;
        if ($this->anchor instanceof NdjsonCheckpointLog) {
            try {
                // created empty when the copy is set up: until then, a table without checkpoint has nothing to compare
                $anchored = $this->anchor->exists() ? $this->anchor->read() : null;
            } catch (\Throwable $throwable) {
                $this->logger->error('The anchored copy of the checkpoints could not be read, the tables are verified without it: {error}', ['error' => $throwable->getMessage(), 'exception' => $throwable]);
                $unreadable = true;
            }
        }

        $manager = new IntegrityManager($this->provider);
        $failure = null;
        foreach (array_keys($manager->getChainedTables()) as $auditTable) {
            // the record of a run that fails is dated when it started, as the others
            $startedAt = new \DateTimeImmutable();

            try {
                $report = $manager->verify($auditTable, $this->fromLastSeal, $anchored);
                if ($unreadable) {
                    $report->add(new Violation(ViolationKind::AnchorUnavailable, 'The anchored copy of the checkpoints cannot be read: the table was verified without it.'));
                } elseif ($this->anchor instanceof NdjsonCheckpointLog && null === $anchored && 0 < $report->checkpoints) {
                    $report->add(new Violation(ViolationKind::AnchorUnavailable, 'The anchored copy of the checkpoints does not exist, although the table has checkpoints: they were never published, or the copy was deleted.'));
                }
            } catch (\Throwable $throwable) {
                // reported as unverifiable, in the event too, so that the listeners that alert on a violation alert on it
                $this->logger->error('Audit table "{table}" could not be verified: {error}', ['table' => $auditTable, 'error' => $throwable->getMessage(), 'exception' => $throwable]);
                $failure ??= $throwable;
                $report = new IntegrityReport($auditTable, startedAt: $startedAt);
                $report->add(new Violation(ViolationKind::Unverifiable, \sprintf('The table could not be verified: %s', $throwable->getMessage())));
                $this->dispatch($report, $this->recordVerification($manager, $report, false, $failure), $failure);

                continue;
            }

            // the first violations only: a broken table can hold thousands (a notice is given once per kind)
            $context = $report->toArray();
            $context['violations'] = \array_slice($context['violations'], 0, self::LOGGED_FINDINGS);
            if ($report->isValid()) {
                $this->logger->info('Audit table "{table}" verified: {entries} entries, no violation.', $context);
            } else {
                $this->logger->error('Audit table "{table}" failed its verification: {violation_count} violation(s).', $context);
            }

            $this->dispatch($report, $this->recordVerification($manager, $report, null !== $anchored, $failure), $failure);
        }

        if ($failure instanceof \Throwable) {
            throw $failure;
        }
    }

    /**
     * Stores the record of a verification, null when "verify.record" is off or when it cannot be stored (logged, kept in
     * $failure when it is the first error, or when it cannot be stored on this host).
     */
    private function recordVerification(IntegrityManager $manager, IntegrityReport $report, bool $anchored, ?\Throwable &$failure): ?VerificationRecord
    {
        if (!$this->record) {
            return null;
        }

        try {
            return $manager->recordVerification($report, $anchored);
        } catch (\Throwable $throwable) {
            $this->logger->error('The verification of audit table "{table}" could not be recorded: {error}', ['table' => $report->auditTable, 'error' => $throwable->getMessage(), 'exception' => $throwable]);
            if ($throwable instanceof \LogicException) {
                // a host that cannot record (the verify keys without the signing key) cannot by retrying: the run is
                // not retried, even when another error came first
                $failure = $failure instanceof UnrecoverableMessageHandlingException ? $failure : new UnrecoverableMessageHandlingException($throwable->getMessage(), 0, $throwable);
            } else {
                $failure ??= $throwable;
            }

            return null;
        }
    }

    /**
     * Dispatches ChainVerifiedEvent: a listener that fails (an alert that cannot be sent) is logged, kept in $failure
     * when it is the first error, and does not stop the verification of the other tables.
     */
    private function dispatch(IntegrityReport $report, ?VerificationRecord $record, ?\Throwable &$failure): void
    {
        try {
            $this->dispatcher->dispatch(new ChainVerifiedEvent($report, $record));
        } catch (\Throwable $throwable) {
            $this->logger->error('A listener of ChainVerifiedEvent failed for audit table "{table}": {error}', ['table' => $report->auditTable, 'error' => $throwable->getMessage(), 'exception' => $throwable]);
            $failure ??= $throwable;
        }
    }
}
