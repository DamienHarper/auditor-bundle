<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Viewer;

use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Provider\Doctrine\Persistence\Revert\Reverter;
use DH\Auditor\Provider\Doctrine\Persistence\Revert\RevertStore;
use DH\Auditor\Revert\ConflictStrategy;
use DH\Auditor\Revert\Obstacle;
use DH\Auditor\Revert\ObstacleKind;
use DH\Auditor\Revert\Reference;
use DH\Auditor\Revert\RevertOperation;
use DH\Auditor\Revert\RevertPlan;
use DH\AuditorBundle\History\HistoryPhraser;
use DH\AuditorBundle\History\Part\ObjectReference;
use DH\AuditorBundle\Tests\Controller\RevertControllerTest;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Reverts of the actions shown by the viewer ("viewer.revert_role"): who may ask for one, and what it would do.
 *
 * @see RevertControllerTest
 */
final readonly class ActionReverts
{
    /**
     * Length of a value beyond which the plan cuts it.
     */
    private const int MAX_VALUE_LENGTH = 200;

    /**
     * Shown instead of a value that the read scope hides.
     */
    private const string HIDDEN = '***';

    /**
     * Obstacles whose message says more than their kind: a reason given by the database, the application or Doctrine.
     */
    private const array EXPLAINED = [ObstacleKind::Rejected, ObstacleKind::Unsupported, ObstacleKind::NotAudited];

    public function __construct(
        private DoctrineProvider $provider,
        private AuthorizationCheckerInterface $authorizationChecker,
        private HistoryPhraser $phraser,
        private string $role,
    ) {}

    public function isGranted(): bool
    {
        return $this->authorizationChecker->isGranted($this->role);
    }

    /**
     * Whether the reader sees the whole action, in a format that can be reverted. The reverter reads every entry of the
     * transaction: without this check, it would change objects whose audit the view roles or the read scope hide.
     *
     * @param array<string, list<Entry>> $visible entries of the action that the reader may view, by entity
     */
    public function isRevertible(string $transactionId, array $visible): bool
    {
        $keys = [];
        foreach ($visible as $entries) {
            foreach ($entries as $entry) {
                $keys[self::key($entry)] = true;
            }
        }

        $entries = $this->reverter()->getEntries([$transactionId]);

        return [] !== $entries && array_all($entries, static fn (Entry $entry): bool => 2 <= $entry->schemaVersion && isset($keys[self::key($entry)]));
    }

    public function plan(string $transactionId, ConflictStrategy $strategy): RevertPlan
    {
        return $this->reverter()->plan($transactionId, $strategy);
    }

    /**
     * @param string $fingerprint the one of the plan that the user confirms: another one is refused
     */
    public function revert(string $transactionId, ConflictStrategy $strategy, string $fingerprint): RevertPlan
    {
        return $this->reverter()->revert($transactionId, $strategy, $fingerprint);
    }

    /**
     * What the plan does, one row per operation. The values come from the whole history of the object and from its current
     * state: they are hidden when the read scope hides a part of that history.
     *
     * @return list<array{kind: string, object: ObjectReference, changes: list<array{field: string, old: null|ObjectReference|string, new: null|ObjectReference|string}>}>
     */
    public function operations(RevertPlan $plan, Reader $reader): array
    {
        return \array_map(function (RevertOperation $operation) use ($reader): array {
            $changes = [];
            foreach ($operation->values as $field => $value) {
                $changes[] = ['field' => $field, 'old' => $this->value($operation->previous[$field] ?? null), 'new' => $this->value($value)];
            }

            if (null !== $operation->field && $operation->target instanceof Reference) {
                $target = $this->object($operation->target);
                $changes[] = 'link' === $operation->kind->value
                    ? ['field' => $operation->field, 'old' => null, 'new' => $target]
                    : ['field' => $operation->field, 'old' => $target, 'new' => null];
            }

            if ($this->hidesHistory($operation->object, $reader)) {
                $hide = static fn (mixed $value): ?string => null === $value ? null : self::HIDDEN;
                $changes = \array_map(static fn (array $change): array => ['old' => $hide($change['old']), 'new' => $hide($change['new'])] + $change, $changes);
            }

            return ['kind' => $operation->kind->value, 'object' => $this->object($operation->object, $operation->label), 'changes' => $changes];
        }, $plan->operations);
    }

    /**
     * Obstacles or notices of a plan. An object of an entity that the reader may not view is left out: another object may
     * refer to the ones of the action without being part of it.
     *
     * @param list<Obstacle> $obstacles
     *
     * @return list<array{kind: string, object: ?ObjectReference, field: ?string, reason: ?string}>
     */
    public function obstacles(array $obstacles, Reader $reader): array
    {
        $readable = $reader->getReadableEntities();

        return \array_map(function (Obstacle $obstacle) use ($readable, $reader): array {
            if (!$obstacle->object instanceof Reference) {
                // the whole action, which the reader sees; what the message holds may be out of the read scope
                return ['kind' => $obstacle->kind->value, 'object' => null, 'field' => null, 'reason' => $this->hasReadScope() ? null : $obstacle->message];
            }

            $isReadable = \in_array($obstacle->object->class, $readable, true) && $this->isInScope($obstacle->object, $reader);

            return [
                'kind' => $obstacle->kind->value,
                'object' => $isReadable ? $this->object($obstacle->object) : null,
                'field' => $isReadable ? $obstacle->field : null,
                // the message names the object, and may hold a value
                'reason' => $isReadable && \in_array($obstacle->kind, self::EXPLAINED, true) && !$this->hidesHistory($obstacle->object, $reader) ? $obstacle->message : null,
            ];
        }, $obstacles);
    }

    /**
     * Whether the read scope, when there is one, lets the reader see at least one entry of the object.
     */
    private function isInScope(Reference $object, Reader $reader): bool
    {
        return !$this->hasReadScope()
            || [] !== $reader->createQuery($object->class, ['object_id' => $object->id, 'page_size' => 1])->execute();
    }

    /**
     * Whether the read scope, when there is one, hides entries of the object.
     */
    private function hidesHistory(Reference $object, Reader $reader): bool
    {
        return $this->hasReadScope()
            && $reader->createQuery($object->class, ['object_id' => $object->id])->count() < RevertStore::query($this->provider, $object->class)->addFilter(new SimpleFilter(Query::OBJECT_ID, $object->id))->count();
    }

    private function hasReadScope(): bool
    {
        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);

        return null !== $configuration->getReadScope();
    }

    private static function key(Entry $entry): string
    {
        // the ids of two audit tables may be the same
        return serialize([$entry->id, $entry->type, $entry->objectId, $entry->getDiffSource()['class'] ?? null]);
    }

    private function reverter(): Reverter
    {
        return new Reverter($this->provider);
    }

    private function object(Reference $object, string $label = ''): ObjectReference
    {
        return new ObjectReference($object->class, $object->id, '' === $label || $label === (string) $object
            ? \sprintf('%s #%s', $this->phraser->entityName($object->class), $object->id)
            : $label);
    }

    private function value(mixed $value): ObjectReference|string|null
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof Reference) {
            return $this->object($value);
        }

        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);

        return mb_strimwidth(false === $json ? '?' : $json, 0, self::MAX_VALUE_LENGTH, '…', 'UTF-8');
    }
}
