<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Profiler;

/**
 * What became of a change, as far as the audit log is concerned.
 *
 * @internal
 */
enum Outcome: string
{
    case Audited = 'audited';

    /** The entity is not audited: the reason is the one of the provider. */
    case NotAudited = 'not_audited';
    case OnlyIgnoredFields = 'only_ignored_fields';
    case NoDifference = 'no_difference';
    case StoppedByListener = 'stopped_by_listener';
    case RolledBack = 'rolled_back';
    case NotCommitted = 'not_committed';
    case EntityManagerNotAudited = 'entity_manager_not_audited';
    case MissingMiddleware = 'missing_middleware';
    case Unexplained = 'unexplained';

    /**
     * Whether the audit entry is missing for a reason the application probably did not choose.
     */
    public function isSuspicious(): bool
    {
        return match ($this) {
            self::EntityManagerNotAudited, self::MissingMiddleware, self::Unexplained => true,
            default => false,
        };
    }

    public function describe(): string
    {
        return match ($this) {
            self::Audited => 'an audit entry has been written',
            self::NotAudited => 'the entity is not audited',
            self::OnlyIgnoredFields => 'none of the changed fields is audited',
            self::NoDifference => 'there is nothing to write: the old and the new values are the same for the audit log',
            self::StoppedByListener => 'a listener of LifecycleEvent stopped its propagation',
            self::RolledBack => 'the flush failed, or its database transaction has been rolled back',
            self::NotCommitted => 'the database transaction had not been committed when the profile was saved',
            self::EntityManagerNotAudited => 'the auditor does not listen to its entity manager: is it one of the "auditing_services"?',
            self::MissingMiddleware => 'the auditor middleware is not configured on its connection',
            self::Unexplained => 'no audit entry has been written, run "audit:doctor" to find out why',
        };
    }
}
