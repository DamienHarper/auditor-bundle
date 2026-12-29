<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Profiler;

/**
 * An INSERT, UPDATE or DELETE statement run outside of a flush: no listener of the ORM sees it, it is not audited.
 *
 * @internal
 */
final class DirectWrite
{
    public function __construct(
        public readonly string $connectionName,
        public readonly string $table,
        public readonly string $sql,
        public int $count = 1,
    ) {}
}
