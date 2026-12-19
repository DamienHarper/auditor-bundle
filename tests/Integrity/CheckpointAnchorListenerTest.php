<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Integrity;

use DH\Auditor\Event\CheckpointCreatedEvent;
use DH\Auditor\Integrity\Anchor\NdjsonCheckpointLog;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointKind;
use DH\AuditorBundle\Integrity\CheckpointAnchorListener;
use DH\AuditorBundle\Tests\Fixtures\Integrity\MemoryCheckpointPublisher;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class CheckpointAnchorListenerTest extends TestCase
{
    public function testEveryPublisherIsTriedThenTheFirstFailureIsThrownAfterTheOtherListeners(): void
    {
        $down = new MemoryCheckpointPublisher(fails: true);
        $up = new MemoryCheckpointPublisher();
        $checkpoint = new Checkpoint('post_audit', CheckpointKind::Seal, 1, str_repeat('a', 64), null, createdAt: new \DateTimeImmutable('2026-12-17 12:00:00'), id: 1);
        $listener = new CheckpointAnchorListener([$down, static fn (): never => throw new \LogicException('Not buildable.'), static fn (): MemoryCheckpointPublisher => $up]);
        $event = new CheckpointCreatedEvent($checkpoint);

        $listener($event);
        $this->assertSame([$checkpoint], $up->published, 'Every publisher is tried, a publisher that cannot be built included.');

        $other = new CheckpointCreatedEvent($checkpoint);
        $listener->throwFailure($other);

        try {
            $listener->throwFailure($event);
            $this->fail('The failure of a publisher should be thrown.');
        } catch (\RuntimeException $runtimeException) {
            $this->assertSame('The publisher is down.', $runtimeException->getMessage(), 'The first failure is thrown.');
        }

        $listener->throwFailure($event);
        new CheckpointAnchorListener([$up])($event);
        $this->assertCount(2, $up->published);
    }

    #[TestWith(['/mnt/worm/checkpoints.ndjson', '/mnt/worm/checkpoints.ndjson'])]
    #[TestWith(['C:\audit\checkpoints.ndjson', 'C:\audit\checkpoints.ndjson'])]
    #[TestWith(['c:/audit/checkpoints.ndjson', 'c:/audit/checkpoints.ndjson'])]
    #[TestWith(['\\\server\share\checkpoints.ndjson', '\\\server\share\checkpoints.ndjson'])]
    #[TestWith(['s3://bucket/checkpoints.ndjson', 's3://bucket/checkpoints.ndjson'])]
    #[TestWith(['var/checkpoints.ndjson', '/app/var/checkpoints.ndjson'])]
    #[TestWith(['checkpoints.ndjson', '/app/checkpoints.ndjson'])]
    #[TestWith(['./var/c:/checkpoints.ndjson', '/app/./var/c:/checkpoints.ndjson'])]
    public function testARelativePathIsResolvedAgainstTheProjectDirectory(string $path, string $resolved): void
    {
        $log = CheckpointAnchorListener::log($path, '/app/');

        $this->assertSame($resolved, new \ReflectionProperty(NdjsonCheckpointLog::class, 'path')->getValue($log));
    }
}
