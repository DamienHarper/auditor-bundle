<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Profiler;

use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectQueryEvent;
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectQueryOutcome;

/**
 * An INSERT, UPDATE or DELETE statement run outside of a flush: no listener of the ORM sees it. Its changes are
 * audited only when the provider says so (`direct_queries: 'audit'`, DirectQueryEvent).
 *
 * @internal
 */
final class DirectWrite
{
    /** Runs whose changes the provider recorded. */
    public int $audited = 0;

    /** Runs reported by a warning (`direct_queries: 'warn'`). */
    public int $reported = 0;

    /** Runs the provider could not audit (`direct_queries_unsupported: 'log'`). */
    public int $notAudited = 0;

    /** Rows whose changes the provider recorded. */
    public int $changes = 0;

    /** Why the provider could not audit it. */
    public ?string $reason = null;

    public function __construct(
        public readonly string $connectionName,
        public readonly string $table,
        public readonly string $sql,
        public int $count = 1,
    ) {}

    /**
     * What the provider told of one of its runs.
     */
    public function tell(DirectQueryEvent $event): void
    {
        match ($event->outcome) {
            DirectQueryOutcome::Audited => ++$this->audited,
            DirectQueryOutcome::Reported => ++$this->reported,
            DirectQueryOutcome::NotAudited => ++$this->notAudited,
        };
        $this->changes += $event->changes;
        $this->reason ??= $event->reason;
    }

    /**
     * Counts the runs of another record of the same statement with these.
     */
    public function absorb(self $write): void
    {
        $this->count += $write->count;
        $this->audited += $write->audited;
        $this->reported += $write->reported;
        $this->notAudited += $write->notAudited;
        $this->changes += $write->changes;
        $this->reason ??= $write->reason;
    }
}
