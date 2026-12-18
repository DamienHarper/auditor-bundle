<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Integrity;

use DH\Auditor\Event\CheckpointCreatedEvent;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointKind;
use DH\AuditorBundle\Integrity\CheckpointAnchorListener;
use DH\AuditorBundle\Tests\Fixtures\Integrity\MemoryCheckpointPublisher;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class CheckpointAnchorListenerTest extends TestCase
{
    public function testEveryPublisherIsTriedThenTheFirstFailureIsThrown(): void
    {
        $down = new MemoryCheckpointPublisher(fails: true);
        $up = new MemoryCheckpointPublisher();
        $checkpoint = new Checkpoint('post_audit', CheckpointKind::Seal, 1, str_repeat('a', 64), null, createdAt: new \DateTimeImmutable('2026-12-17 12:00:00'), id: 1);

        try {
            new CheckpointAnchorListener([$down, $up])(new CheckpointCreatedEvent($checkpoint));
            $this->fail('The failure of a publisher should be thrown.');
        } catch (\RuntimeException $runtimeException) {
            $this->assertSame('The publisher is down.', $runtimeException->getMessage());
        }

        $this->assertSame([$checkpoint], $up->published);

        new CheckpointAnchorListener([$up])(new CheckpointCreatedEvent($checkpoint));
        $this->assertCount(2, $up->published);
    }
}
