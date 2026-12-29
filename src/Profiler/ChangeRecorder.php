<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Profiler;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware\AuditorDriver;
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectQueryEvent;
use DH\Auditor\Provider\Doctrine\Auditing\NotAuditedReason;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Helper\DoctrineHelper;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Provider\Service\AuditingServiceInterface;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\PersistentCollection;
use Doctrine\ORM\UnitOfWork;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Records, for the profiler, the changes of every flush and what became of them in the audit log.
 *
 * The audit entries are written when the database transaction is committed: the changes, the entries and the direct
 * writes of a connection wait there, and are told once the outcome of its transaction is known.
 *
 * @phpstan-import-type Row from Change
 *
 * @internal
 */
final class ChangeRecorder implements ResetInterface
{
    /**
     * Changes and entries, and direct writes, kept until the next reset: a long import must not fill the memory.
     */
    public const int MAX_RECORDS = 1_000;

    /** After the subscriber of the provider, so that the changes made by the other listeners are seen as it sees them. */
    public const int ON_FLUSH_PRIORITY = -1_025;

    /** Before the other listeners, whose direct writes are not part of the flush any more. */
    public const int POST_FLUSH_PRIORITY = 1_024;

    private const string SAVEPOINT_PATTERN = '/^\s*+(SAVEPOINT|SAVE\s++TRANSACTION|ROLLBACK\s++TO\s++SAVEPOINT|ROLLBACK\s++TRANSACTION)\s++([^\s;]++)/i';

    /** @var array<string, list<Change|DirectWrite|Entry>> by connection name */
    private array $pending = [];

    /** @var array<string, array<string, int>> number of pending records when each savepoint was created */
    private array $savepoints = [];

    /** @var array<string, int> number of pending records before the flush in progress, until its transaction begins */
    private array $flushStarts = [];

    /** @var array<string, true> connections whose current transaction, or savepoint, is the one of a flush */
    private array $flushing = [];

    /** @var array<string, true> connections in a database transaction, the last one begun at the end */
    private array $transactions = [];

    /** @var array<int, list<Change>> pending changes, by object ID of their entity */
    private array $changesByEntity = [];

    /** @var array<string, array<string, DirectWrite>> latest direct writes of each connection, by statement */
    private array $latestWrites = [];

    /** @var array<string, array<string, DirectWrite>> direct writes settled, by connection and statement */
    private array $settledWrites = [];

    /** @var array<int, true> direct writes recorded past the limit, as runs of a statement already listed */
    private array $uncountedWrites = [];

    /** @var list<Row> changes and entries whose outcome is known */
    private array $rows = [];

    /** @var list<Entry> dispatched outside of a transaction: their other listeners have not run yet */
    private array $looseEntries = [];

    /** @var list<DirectWrite> */
    private array $directWrites = [];

    /**
     * What the provider told of the statements it has just run, until the middleware sees them run: it is dispatched
     * before, from inside the auditor middleware.
     *
     * @var array<string, array<string, list<DirectQueryEvent>>> by connection name and statement
     */
    private array $directQueries = [];

    private int $count = 0;

    private int $writeCount = 0;

    private bool $isTruncated = false;

    private ?string $failure = null;

    /**
     * @param \Closure(): DoctrineProvider $provider the listeners of its entity managers include this one
     * @param \Closure(): ManagerRegistry  $registry
     */
    public function __construct(
        private readonly \Closure $provider,
        private readonly \Closure $registry,
    ) {}

    /**
     * What the panel needs may fail where the application does not, such as an "ignored_columns_resolver" given an
     * entity that has no identifier yet: the flush must not fail with it.
     */
    public function onFlush(OnFlushEventArgs $args): void
    {
        try {
            $this->recordFlush($args->getObjectManager());
        } catch (\Throwable $throwable) {
            $this->failure ??= $throwable->getMessage();
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $connectionName = $this->connectionName($args->getObjectManager()->getConnection());
        if (null === $connectionName) {
            return;
        }

        $this->captureIds($connectionName);
        $this->endFlush($connectionName);
    }

    public function onLifecycleEvent(LifecycleEvent $event): void
    {
        $entry = new Entry($event);
        $changes = array_filter(
            null === $event->entity ? [] : $this->changesByEntity[spl_object_id($event->entity)] ?? [],
            static fn (Change $change): bool => $change->isToldBy($entry),
        );
        // an emptied collection takes the entries left by the changes whose number of entries is known
        $change = array_find($changes, static fn (Change $change): bool => null !== $change->expectedEntries) ?? (array_values($changes)[0] ?? null);
        if ($change instanceof Change) {
            $change->entries[] = $entry;

            return;
        }

        // no change of a flush: soft-deleted entity, inverse side of an association, snapshot, entry dispatched by hand
        $this->record(array_key_last($this->transactions), $entry);
    }

    public function onDirectQuery(DirectQueryEvent $event): void
    {
        $connectionName = $this->connectionName($event->connection);
        if (null === $connectionName) {
            return;
        }

        // a statement that does not start like a write (TRUNCATE, WITH …) is not seen by the middleware: told by the
        // provider alone
        if (null === WriteStatement::table($event->sql)) {
            if (!isset($this->flushing[$connectionName])) {
                $this->recordWrite($connectionName, $event->table, $event->sql, $event);
            }

            return;
        }

        $this->directQueries[$connectionName][$event->sql][] = $event;
    }

    public function recordBegin(string $connectionName): void
    {
        unset($this->transactions[$connectionName], $this->latestWrites[$connectionName]);
        $this->transactions[$connectionName] = true;
        $this->beginFlush($connectionName);
    }

    public function recordCommit(string $connectionName): void
    {
        $this->endTransaction($connectionName, true);
    }

    public function recordRollback(string $connectionName): void
    {
        $this->endTransaction($connectionName, false);
    }

    /**
     * A statement that has just been run.
     */
    public function recordStatement(string $connectionName, string $sql): void
    {
        if (1 === preg_match(self::SAVEPOINT_PATTERN, $sql, $matches)) {
            $this->recordSavepoint($connectionName, $matches[2], 'S' === mb_strtoupper($matches[1][0]));

            return;
        }

        $table = WriteStatement::table($sql);
        $event = $this->takeDirectQuery($connectionName, $sql, null !== $table);
        if (null === $table || isset($this->flushing[$connectionName])) {
            return;
        }

        $this->recordWrite($connectionName, $table, $sql, $event);
    }

    /**
     * The changes, with their audit entries, and the audit entries that tell no change of a flush.
     *
     * @return list<Row>
     */
    public function getRows(): array
    {
        $rows = $this->rows;
        foreach ($this->looseEntries as $entry) {
            $rows[] = $entry->toRow(true);
        }

        foreach ($this->pending as $records) {
            foreach ($records as $record) {
                if (!$record instanceof DirectWrite) {
                    $rows[] = $record->toRow(null);
                }
            }
        }

        return $rows;
    }

    /**
     * Statements run outside of a flush, those of the transactions rolled back left out.
     *
     * @return list<DirectWrite>
     */
    public function getDirectWrites(): array
    {
        $writes = $this->directWrites;
        foreach ($this->pending as $records) {
            foreach ($records as $record) {
                if ($record instanceof DirectWrite) {
                    $writes[] = $record;
                }
            }
        }

        return $writes;
    }

    /**
     * Whether records have been left out because there were too many of them.
     */
    public function isTruncated(): bool
    {
        return $this->isTruncated;
    }

    /**
     * Why changes could not be recorded, null when they could.
     */
    public function getFailure(): ?string
    {
        return $this->failure;
    }

    public function reset(): void
    {
        $this->pending = [];
        $this->savepoints = [];
        $this->flushStarts = [];
        $this->flushing = [];
        $this->transactions = [];
        $this->changesByEntity = [];
        $this->latestWrites = [];
        $this->settledWrites = [];
        $this->uncountedWrites = [];
        $this->rows = [];
        $this->looseEntries = [];
        $this->directWrites = [];
        $this->directQueries = [];
        $this->count = 0;
        $this->writeCount = 0;
        $this->isTruncated = false;
        $this->failure = null;
    }

    private function recordFlush(EntityManagerInterface $entityManager): void
    {
        $connectionName = $this->connectionName($entityManager->getConnection());
        if (null === $connectionName) {
            return;
        }

        if (isset($this->flushStarts[$connectionName])) {
            // the flush before this one failed before its transaction began
            $this->settlePending($connectionName, $this->flushStarts[$connectionName], false);
        }

        $this->flushStarts[$connectionName] = \count($this->pending[$connectionName] ?? []);

        $unitOfWork = $entityManager->getUnitOfWork();
        $missing = $this->missingSetup($entityManager);
        foreach ($unitOfWork->getScheduledEntityInsertions() as $entity) {
            $this->recordChange($connectionName, $entityManager, 'insert', $entity, $this->changedFields($unitOfWork, $entity), $missing);
        }

        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            $fields = $this->changedFields($unitOfWork, $entity);
            // none when only a collection of the entity has changed
            if ([] !== $fields) {
                $this->recordChange($connectionName, $entityManager, 'update', $entity, $fields, $missing);
            }
        }

        foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
            $this->recordChange($connectionName, $entityManager, 'remove', $entity, [], $missing);
        }

        // the other associations are fields of the entities above
        foreach ($unitOfWork->getScheduledCollectionUpdates() as $collection) {
            $this->recordCollection($connectionName, $entityManager, 'associate', $collection, \count($collection->getInsertDiff()), $missing);
            $this->recordCollection($connectionName, $entityManager, 'dissociate', $collection, \count($collection->getDeleteDiff()), $missing);
        }

        foreach ($unitOfWork->getScheduledCollectionDeletions() as $collection) {
            $this->recordCollection($connectionName, $entityManager, 'dissociate', $collection, null, $missing);
        }
    }

    /**
     * The collections, told apart, and the fields left null by an insertion are not changes.
     *
     * @return list<string>
     */
    private function changedFields(UnitOfWork $unitOfWork, object $entity): array
    {
        return array_keys(array_filter(
            $unitOfWork->getEntityChangeSet($entity),
            static fn (array|PersistentCollection $change): bool => \is_array($change) && $change !== [null, null],
        ));
    }

    /**
     * @param PersistentCollection<array-key, object> $collection
     * @param ?int                                    $targets    number of targets added or removed, null when it is not known
     */
    private function recordCollection(string $connectionName, EntityManagerInterface $entityManager, string $type, PersistentCollection $collection, ?int $targets, ?Outcome $missing): void
    {
        $owner = $collection->getOwner();
        $mapping = $collection->getMapping();
        // the rows of the join table are written from the owning side, and go with a removed owner
        if (0 === $targets || null === $owner || !$mapping->isManyToManyOwningSide() || $entityManager->getUnitOfWork()->isScheduledForDelete($owner)) {
            return;
        }

        $this->recordChange($connectionName, $entityManager, $type, $owner, [$mapping->fieldName], $missing, $targets);
    }

    /**
     * @param list<string> $fieldNames
     */
    private function recordChange(string $connectionName, EntityManagerInterface $entityManager, string $type, object $entity, array $fieldNames, ?Outcome $missing, ?int $expectedEntries = 1): void
    {
        if ($this->isFull($this->count)) {
            return;
        }

        $provider = ($this->provider)();
        $class = DoctrineHelper::getRealClassName($entity);
        $reason = $provider->getNotAuditedReason($entity);
        if (NotAuditedReason::EntityNotAuditable === $reason && !$this->isAuditing($entityManager)) {
            // the provider only reads the attributes of the entities of the auditing entity managers
            $attribute = $entityManager->getClassMetadata($entity::class)->getReflectionClass()->getAttributes(Auditable::class)[0] ?? null;
            if (null !== $attribute) {
                $missing = Outcome::EntityManagerNotAudited;
                $reason = $attribute->newInstance()->enabled ? null : NotAuditedReason::EntityDisabled;
            }
        }

        $isCollection = 'associate' === $type || 'dissociate' === $type;
        $fields = [];
        foreach ($fieldNames as $fieldName) {
            // of no interest when nothing of the entity is audited
            $fieldReason = $reason instanceof NotAuditedReason || $missing instanceof Outcome ? null : $provider->getNotAuditedReason($entity, $fieldName);
            // "audited_columns" does not apply to the to-many associations
            $fields[$fieldName] = $isCollection && NotAuditedReason::FieldNotListed === $fieldReason ? null : $fieldReason?->describe();
        }

        $change = new Change(
            $type,
            $class,
            null,
            $fields,
            match (true) {
                $reason instanceof NotAuditedReason => Outcome::NotAudited,
                $missing instanceof Outcome => $missing,
                'insert' !== $type && [] !== $fields && !\in_array(null, $fields, true) => Outcome::OnlyIgnoredFields,
                default => null,
            },
            $reason?->describe(),
            $entity,
            $entityManager,
            $expectedEntries,
        );
        $change->captureId();
        $this->record($connectionName, $change);
        $this->changesByEntity[spl_object_id($entity)][] = $change;
    }

    /**
     * @param ?string $connectionName connection whose transaction tells what becomes of the record, null outside of a
     *                                transaction
     */
    private function record(?string $connectionName, Change|DirectWrite|Entry $record): bool
    {
        // the direct writes are counted apart: those on the tables that are not audited must not hide the changes
        $isWrite = $record instanceof DirectWrite;
        // a run of a statement already listed is added to its line, past the limit too
        $isListed = $isWrite && isset($this->settledWrites[$record->connectionName][$record->sql]);
        if (!$isListed && $this->isFull($isWrite ? $this->writeCount : $this->count)) {
            return false;
        }

        if ($isListed) {
            $this->uncountedWrites[spl_object_id($record)] = true;
        } else {
            $isWrite ? ++$this->writeCount : ++$this->count;
        }
        if (null !== $connectionName) {
            $this->pending[$connectionName][] = $record;
        } elseif ($record instanceof Entry) {
            $this->looseEntries[] = $record;
        } else {
            $this->settle($record, true);
        }

        return true;
    }

    /**
     * What the provider told of the statement that has just run. It is dispatched right before the middleware sees
     * the statement: once a write is seen, what was told before it of the connection is forgotten (a statement whose
     * SQL another middleware rewrote, a listener that failed).
     */
    private function takeDirectQuery(string $connectionName, string $sql, bool $isWrite): ?DirectQueryEvent
    {
        $event = $this->directQueries[$connectionName][$sql][0] ?? null;
        if ($isWrite) {
            unset($this->directQueries[$connectionName]);
        }

        return $event;
    }

    private function recordWrite(string $connectionName, string $table, string $sql, ?DirectQueryEvent $event): void
    {
        $isInTransaction = isset($this->transactions[$connectionName]);
        $write = $this->latestWrites[$connectionName][$sql] ?? null;
        if ($isInTransaction && $write instanceof DirectWrite) {
            ++$write->count;
            if ($event instanceof DirectQueryEvent) {
                $write->tell($event);
            }

            return;
        }

        $write = new DirectWrite($connectionName, $table, $sql);
        if ($event instanceof DirectQueryEvent) {
            $write->tell($event);
        }

        if ($this->record($isInTransaction ? $connectionName : null, $write) && $isInTransaction) {
            $this->latestWrites[$connectionName][$sql] = $write;
        }
    }

    private function isFull(int $count): bool
    {
        if ($count < self::MAX_RECORDS) {
            return false;
        }

        return $this->isTruncated = true;
    }

    private function recordSavepoint(string $connectionName, string $savepoint, bool $isCreated): void
    {
        unset($this->latestWrites[$connectionName]);
        $pending = \count($this->pending[$connectionName] ?? []);
        if ($isCreated) {
            // the savepoint of a flush run inside a transaction is created after onFlush
            $this->savepoints[$connectionName][$savepoint] = $this->flushStarts[$connectionName] ?? $pending;
            $this->beginFlush($connectionName);

            return;
        }

        $this->endFlush($connectionName);
        $this->settlePending($connectionName, $this->savepoints[$connectionName][$savepoint] ?? $pending, false);
    }

    private function endTransaction(string $connectionName, bool $isCommitted): void
    {
        $this->endFlush($connectionName);
        $this->settlePending($connectionName, 0, $isCommitted);
        unset($this->pending[$connectionName], $this->savepoints[$connectionName], $this->transactions[$connectionName], $this->latestWrites[$connectionName]);
    }

    /**
     * The outcome of the pending records of a connection is known, from the given one.
     */
    private function settlePending(string $connectionName, int $offset, bool $isCommitted): void
    {
        $this->captureIds($connectionName);
        $pending = $this->pending[$connectionName] ?? [];
        foreach (array_splice($pending, $offset) as $record) {
            $this->settle($record, $isCommitted);
        }

        $this->pending[$connectionName] = $pending;
    }

    /**
     * Keeps what the profiler shows: the entities are not referenced any more.
     */
    /**
     * The runs of a statement are counted together, whatever the transactions they ran in (the provider runs each
     * audited statement in a transaction of its own under autocommit): one record each.
     */
    private function settleWrite(DirectWrite $write): void
    {
        $settled = $this->settledWrites[$write->connectionName][$write->sql] ?? null;
        if (!$settled instanceof DirectWrite) {
            $this->directWrites[] = $this->settledWrites[$write->connectionName][$write->sql] = $write;

            return;
        }

        $settled->absorb($write);
        if (!isset($this->uncountedWrites[spl_object_id($write)])) {
            --$this->writeCount;
        }
    }

    private function settle(Change|DirectWrite|Entry $record, bool $isCommitted): void
    {
        if ($record instanceof Change) {
            $entityId = spl_object_id($record->entity);
            $this->changesByEntity[$entityId] = array_values(array_filter(
                $this->changesByEntity[$entityId] ?? [],
                static fn (Change $change): bool => $change !== $record,
            ));
            if ([] === $this->changesByEntity[$entityId]) {
                unset($this->changesByEntity[$entityId]);
            }
        }

        if (!$record instanceof DirectWrite) {
            $this->rows[] = $record->toRow($isCommitted);
        } else {
            if ($isCommitted) {
                $this->settleWrite($record);
            }

            unset($this->uncountedWrites[spl_object_id($record)]);
        }
    }

    private function captureIds(string $connectionName): void
    {
        foreach ($this->pending[$connectionName] ?? [] as $record) {
            if ($record instanceof Change) {
                $record->captureId();
            }
        }
    }

    /**
     * The transaction, or the savepoint, that has just been created is the one of the flush, if any.
     */
    private function beginFlush(string $connectionName): void
    {
        if (isset($this->flushStarts[$connectionName])) {
            unset($this->flushStarts[$connectionName]);
            $this->flushing[$connectionName] = true;
        }
    }

    private function endFlush(string $connectionName): void
    {
        unset($this->flushing[$connectionName], $this->flushStarts[$connectionName]);
    }

    /**
     * What prevents the changes of an entity manager from being audited, whatever the entity.
     */
    private function missingSetup(EntityManagerInterface $entityManager): ?Outcome
    {
        $subscriber = ($this->provider)()->getDoctrineSubscriber();

        return match (true) {
            !\in_array($subscriber, $entityManager->getEventManager()->getListeners(Events::onFlush), true) => Outcome::EntityManagerNotAudited,
            !$subscriber->getWrappedDriver($entityManager->getConnection()->getDriver()) instanceof AuditorDriver => Outcome::MissingMiddleware,
            default => null,
        };
    }

    /**
     * Two entity managers may share a connection, and its listeners.
     */
    private function isAuditing(EntityManagerInterface $entityManager): bool
    {
        return array_any(($this->provider)()->getAuditingServices(), static function (AuditingServiceInterface $service) use ($entityManager): bool {
            \assert($service instanceof AuditingService);

            // the service may be a proxy of the entity manager
            return $service->getEntityManager()->getUnitOfWork() === $entityManager->getUnitOfWork();
        });
    }

    /**
     * Null for a connection that is not one of DoctrineBundle.
     */
    private function connectionName(Connection $connection): ?string
    {
        $registry = ($this->registry)();
        foreach (array_keys($registry->getConnectionNames()) as $name) {
            // not opened, only built, and once
            if ($connection === $registry->getConnection($name)) {
                return $name;
            }
        }

        return null;
    }
}
