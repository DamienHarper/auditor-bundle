<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Profiler;

use Doctrine\ORM\EntityManagerInterface;

/**
 * A change found in a flush: an entity inserted, updated or removed, or targets added to (removed from) one of its
 * many-to-many associations.
 *
 * @phpstan-type Row array{type: string, class: string, id: ?string, fields: array<string, ?string>, targets: list<string>, entries: int, outcome: string, reason: string, suspicious: bool, direct: bool}
 *
 * @internal
 */
final class Change
{
    /** @var list<Entry> */
    public array $entries = [];

    /**
     * @param array<string, ?string> $fields          changed fields, with the reason why each one is not audited
     * @param ?Outcome               $expectedOutcome known since the flush, null when an audit entry is expected
     * @param ?int                   $expectedEntries number of audit entries that tell the change, null when it is not known
     */
    public function __construct(
        public readonly string $type,
        public readonly string $class,
        public ?string $id,
        public readonly array $fields,
        public readonly ?Outcome $expectedOutcome,
        public readonly ?string $reason,
        public readonly object $entity,
        public readonly EntityManagerInterface $entityManager,
        public readonly ?int $expectedEntries = 1,
    ) {}

    /**
     * Whether $entry tells this change. Two flushes of a same transaction may change an entity twice: a change takes no
     * more entries than expected, and the fields tell apart the ones of an update or of an association.
     */
    public function isToldBy(Entry $entry): bool
    {
        return $this->type === $entry->type
            && !$this->expectedOutcome instanceof Outcome
            && (null === $this->expectedEntries || \count($this->entries) < $this->expectedEntries)
            && (\in_array($this->type, ['insert', 'remove'], true) || [] !== array_intersect_key($this->fields, array_flip($entry->fields)));
    }

    /**
     * The identifier of an inserted entity is known once the flush has run it, and that of a detached entity is not
     * known any more.
     */
    public function captureId(): void
    {
        $unitOfWork = $this->entityManager->getUnitOfWork();
        if (null !== $this->id || !$unitOfWork->isInIdentityMap($this->entity)) {
            return;
        }

        $this->id = implode('-', \array_map(
            static fn (mixed $value): string => \is_scalar($value) || $value instanceof \Stringable ? (string) $value : get_debug_type($value),
            $unitOfWork->getEntityIdentifier($this->entity),
        ));
    }

    /**
     * @param ?bool $isCommitted null when it is not known yet
     *
     * @return Row
     */
    public function toRow(?bool $isCommitted): array
    {
        $outcome = $this->expectedOutcome ?? $this->outcome($isCommitted);

        return [
            'type' => $this->type,
            'class' => $this->class,
            'id' => $this->id,
            'fields' => $this->fields,
            'targets' => array_values(array_filter(\array_map(static fn (Entry $entry): ?string => $entry->target, $this->entries), \is_string(...))),
            'entries' => Outcome::Audited === $outcome ? \count($this->writtenEntries()) : 0,
            'outcome' => $outcome->value,
            'reason' => $this->reason ?? $outcome->describe(),
            'suspicious' => $outcome->isSuspicious(),
            'direct' => false,
        ];
    }

    private function outcome(?bool $isCommitted): Outcome
    {
        return match (true) {
            null === $isCommitted => Outcome::NotCommitted,
            !$isCommitted => Outcome::RolledBack,
            [] !== $this->writtenEntries() => Outcome::Audited,
            [] !== $this->entries => $this->entries[0]->outcome(),
            // a collection replaced while it was empty
            'dissociate' === $this->type, 'update' === $this->type => Outcome::NoDifference,
            default => Outcome::Unexplained,
        };
    }

    /**
     * @return list<Entry>
     */
    private function writtenEntries(): array
    {
        return array_values(array_filter($this->entries, static fn (Entry $entry): bool => Outcome::Audited === $entry->outcome()));
    }
}
