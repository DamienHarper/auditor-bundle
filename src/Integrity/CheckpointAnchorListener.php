<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Integrity;

use DH\Auditor\Event\CheckpointCreatedEvent;
use DH\Auditor\Integrity\Anchor\CheckpointPublisherInterface;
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
}
