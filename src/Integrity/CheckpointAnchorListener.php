<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Integrity;

use DH\Auditor\Event\CheckpointCreatedEvent;
use DH\Auditor\Integrity\Anchor\CheckpointPublisherInterface;
use DH\Auditor\Integrity\Anchor\NdjsonCheckpointLog;
use DH\AuditorBundle\Tests\Integrity\CheckpointAnchorListenerTest;

/**
 * Copies each checkpoint, once committed, outside of the database ("providers.doctrine.integrity.anchor"): to the
 * file of "anchor.path", then to each of the "anchor.publishers".
 *
 * Every publisher is tried; the first failure is then thrown, so that the provider reports the checkpoint as stored
 * but not published (CheckpointDispatchException) and "audit:checkpoint" exits with 1.
 *
 * @see CheckpointAnchorListenerTest
 */
final readonly class CheckpointAnchorListener
{
    /**
     * Priority of the listener: before those of the application, one of which could fail or stop the propagation.
     */
    public const int PRIORITY = 1_024;

    /**
     * @param iterable<CheckpointPublisherInterface> $publishers
     */
    public function __construct(private iterable $publishers) {}

    /**
     * @throws \Throwable the first failure of a publisher
     */
    public function __invoke(CheckpointCreatedEvent $event): void
    {
        $failure = null;
        foreach ($this->publishers as $publisher) {
            try {
                $publisher->publish($event->checkpoint);
            } catch (\Throwable $throwable) {
                $failure ??= $throwable;
            }
        }

        if ($failure instanceof \Throwable) {
            throw $failure;
        }
    }

    /**
     * The file of "anchor.path": a relative path is resolved against the project directory, so that every process
     * (web, worker, command) writes to the same file whatever its working directory.
     *
     * @internal factory of the service
     */
    public static function log(string $path, string $projectDir): NdjsonCheckpointLog
    {
        $absolute = str_starts_with($path, '/') || str_starts_with($path, '\\') || 1 === preg_match('#^([A-Za-z]:[\\\/]|[A-Za-z][A-Za-z0-9+.-]*://)#', $path);

        return new NdjsonCheckpointLog($absolute ? $path : mb_rtrim($projectDir, '/\\').'/'.$path);
    }
}
