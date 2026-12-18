<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Fixtures\Integrity;

use DH\Auditor\Integrity\Anchor\CheckpointPublisherInterface;
use DH\Auditor\Integrity\Checkpoint;

/**
 * Keeps the checkpoints it is given; fails on demand.
 */
final class MemoryCheckpointPublisher implements CheckpointPublisherInterface
{
    /**
     * @var list<Checkpoint>
     */
    public array $published = [];

    public function __construct(public bool $fails = false) {}

    public function publish(Checkpoint $checkpoint): void
    {
        if ($this->fails) {
            throw new \RuntimeException('The publisher is down.');
        }

        $this->published[] = $checkpoint;
    }
}
