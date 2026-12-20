<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Integrity;

use DH\Auditor\Event\CheckpointCreatedEvent;
use DH\Auditor\Integrity\Anchor\CheckpointPublisherInterface;
use DH\Auditor\Integrity\Anchor\NdjsonCheckpointLog;
use DH\AuditorBundle\Tests\Integrity\CheckpointAnchorListenerTest;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Copies each checkpoint, once committed, outside of the database ("providers.doctrine.integrity.anchor"): to the
 * file of "anchor.path", then to each of the "anchor.publishers".
 *
 * The copy is made before the listeners of the application (PRIORITY), so that one of them that fails does not skip it
 * (the event cannot be stopped). Every publisher is tried, a publisher that cannot be built included; the first
 * failure is then thrown after the listeners of the application (FAILURE_PRIORITY), so that a copy that fails does not
 * skip them either, and the provider reports the checkpoint as stored but not published (CheckpointDispatchException):
 * "audit:checkpoint" exits with 1.
 *
 * @see CheckpointAnchorListenerTest
 */
final readonly class CheckpointAnchorListener
{
    /**
     * Priority of the copy: before the listeners of the application, one of which could fail.
     */
    public const int PRIORITY = 1_024;

    /**
     * Priority of the listener that throws the failure of the copy: after the listeners of the application.
     */
    public const int FAILURE_PRIORITY = PHP_INT_MIN;

    /**
     * @var \WeakMap<CheckpointCreatedEvent, \Throwable>
     */
    private \WeakMap $failures;

    private LoggerInterface $logger;

    /**
     * @param iterable<CheckpointPublisherInterface|(\Closure(): CheckpointPublisherInterface)> $publishers built at
     *                                                                                                      each use when
     *                                                                                                      given as closures
     */
    public function __construct(private iterable $publishers, ?LoggerInterface $logger = null)
    {
        $this->failures = new \WeakMap();
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Publishes the checkpoint everywhere; the first failure is kept for throwFailure().
     */
    public function __invoke(CheckpointCreatedEvent $event): void
    {
        $failure = null;
        foreach ($this->publishers as $publisher) {
            try {
                ($publisher instanceof \Closure ? $publisher() : $publisher)->publish($event->checkpoint);
            } catch (\Throwable $throwable) {
                // logged at once: a listener of the application that fails afterwards would keep throwFailure() from
                // running, and its error alone would be thrown
                $this->logger->error('The checkpoint #{checkpoint} of audit table "{table}" could not be copied outside the database: {error}', ['checkpoint' => $event->checkpoint->id, 'table' => $event->checkpoint->auditTable, 'error' => $throwable->getMessage(), 'exception' => $throwable]);
                $failure ??= $throwable;
            }
        }

        if ($failure instanceof \Throwable) {
            $this->failures[$event] = $failure;
        }
    }

    /**
     * @throws \Throwable the first failure of a publisher for this checkpoint
     */
    public function throwFailure(CheckpointCreatedEvent $event): void
    {
        $failure = $this->failures[$event] ?? null;
        if ($failure instanceof \Throwable) {
            unset($this->failures[$event]);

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
        return new NdjsonCheckpointLog(self::isAbsolutePath($path) ? $path : mb_rtrim($projectDir, '/\\').'/'.$path);
    }

    /**
     * Whether a path is absolute: from the root, a Windows drive or a stream wrapper (scheme://).
     *
     * @internal
     */
    public static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/') || str_starts_with($path, '\\') || 1 === preg_match('#^([A-Za-z]:[\\\/]|[A-Za-z][A-Za-z0-9+.-]*://)#', $path);
    }
}
