<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Profiler;

use DH\Auditor\Event\LifecycleEvent;

/**
 * An audit entry, dispatched to the listeners of LifecycleEvent then to the storage.
 *
 * @phpstan-import-type Row from Change
 *
 * @internal
 */
final readonly class Entry
{
    public string $type;

    public string $class;

    public string $id;

    /** @var list<string> audited fields, or the association of an "associate" or "dissociate" entry */
    public array $fields;

    /** Label of the target of an association. */
    public ?string $target;

    /** Written for a direct query (`direct_queries: 'audit'`). */
    public bool $direct;

    public function __construct(public LifecycleEvent $event)
    {
        $payload = $event->getPayload();
        $this->type = self::string($payload['type'] ?? null);
        $this->class = self::string($payload['entity'] ?? null);
        $this->id = self::string($payload['object_id'] ?? null);

        $diffs = \is_string($payload['diffs']) ? json_decode($payload['diffs'], true) : $payload['diffs'];
        $diffs = \is_array($diffs) ? $diffs : [];
        $this->direct = true === ($diffs['direct'] ?? null);
        $target = \is_array($diffs['target'] ?? null) ? $diffs['target'] : null;
        if (null === $target) {
            $this->fields = \array_map(\strval(...), array_keys(\is_array($diffs['changes'] ?? null) ? $diffs['changes'] : []));
            $this->target = null;

            return;
        }

        $source = \is_array($diffs['source'] ?? null) ? $diffs['source'] : [];
        $field = self::string($source['field'] ?? null);
        $this->fields = '' === $field ? [] : [$field];
        $this->target = self::string($target['label'] ?? null);
    }

    /**
     * To ask once the event has been dispatched. The auditor always has a provider that stores the entries, maybe
     * another one than the Doctrine provider: Auditor::disableStorage() refuses to disable the last one.
     */
    public function outcome(): Outcome
    {
        return $this->event->isPropagationStopped() ? Outcome::StoppedByListener : Outcome::Audited;
    }

    /**
     * @param ?bool $isCommitted null when it is not known yet
     *
     * @return Row
     */
    public function toRow(?bool $isCommitted): array
    {
        $outcome = match ($isCommitted) {
            null => Outcome::NotCommitted,
            false => Outcome::RolledBack,
            true => $this->outcome(),
        };

        return [
            'type' => $this->type,
            'class' => $this->class,
            'id' => $this->id,
            'fields' => array_fill_keys($this->fields, null),
            'targets' => null === $this->target ? [] : [$this->target],
            'entries' => Outcome::Audited === $outcome ? 1 : 0,
            'outcome' => $outcome->value,
            'reason' => $outcome->describe(),
            'suspicious' => $outcome->isSuspicious(),
            'direct' => $this->direct,
        ];
    }

    private static function string(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
