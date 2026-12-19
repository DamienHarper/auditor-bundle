<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Integrity;

use DH\Auditor\Event\ChainVerifiedEvent;
use DH\Auditor\Integrity\Anchor\NdjsonCheckpointLog;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\IntegrityManager;
use DH\AuditorBundle\Tests\Integrity\VerifyAuditLogsHandlerTest;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Verifies every chained audit table, as "audit:verify" does, and dispatches a ChainVerifiedEvent per table.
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
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Verifies every chained audit table; a table that cannot be verified is logged and the others are still verified,
     * then its error is thrown (so that Messenger reports the run as failed). A violation is not an error of the run:
     * it is logged and dispatched.
     *
     * @throws \Throwable the anchored copy cannot be read (or does not exist although a table has checkpoints), or the
     *                    first error of a table
     */
    #[AsMessageHandler]
    public function __invoke(VerifyAuditLogsMessage $message): void
    {
        // a copy that cannot be read does not stop the verification: the tables are verified without it
        $anchored = null;
        $anchorFailure = null;
        if ($this->anchor instanceof NdjsonCheckpointLog) {
            try {
                // created by the first checkpoint published: a table without checkpoint has nothing to compare
                $anchored = $this->anchor->exists() ? $this->anchor->read() : null;
            } catch (\Throwable $throwable) {
                $this->logger->error('The anchored copy of the checkpoints could not be read, the tables are verified without it: {error}', ['error' => $throwable->getMessage(), 'exception' => $throwable]);
                $anchorFailure = $throwable;
            }
        }

        $manager = new IntegrityManager($this->provider);
        $failure = null;
        foreach (array_keys($manager->getChainedTables()) as $auditTable) {
            try {
                if ($this->anchor instanceof NdjsonCheckpointLog && null === $anchored && !$anchorFailure instanceof \Throwable && [] !== $manager->getCheckpoints($auditTable)) {
                    $anchorFailure = new \RuntimeException(\sprintf('The anchored copy of the checkpoints does not exist, although audit table "%s" has checkpoints: they were never published, or the copy was deleted.', $auditTable));
                    $this->logger->error($anchorFailure->getMessage(), ['table' => $auditTable, 'exception' => $anchorFailure]);
                }

                $report = $manager->verify($auditTable, $this->fromLastSeal, $anchored);
            } catch (\Throwable $throwable) {
                $this->logger->error('Audit table "{table}" could not be verified: {error}', ['table' => $auditTable, 'error' => $throwable->getMessage(), 'exception' => $throwable]);
                $failure ??= $throwable;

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

            $this->dispatcher->dispatch(new ChainVerifiedEvent($report));
        }

        $failure = $anchorFailure ?? $failure;
        if ($failure instanceof \Throwable) {
            throw $failure;
        }
    }
}
