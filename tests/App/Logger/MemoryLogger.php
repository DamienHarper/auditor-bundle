<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\App\Logger;

use Psr\Log\AbstractLogger;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Logger of the test application: keeps the records of the current request, for the tests of the access log.
 */
final class MemoryLogger extends AbstractLogger implements ResetInterface
{
    /**
     * @var list<array{level: string, message: string, context: array<mixed>}>
     */
    private array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }

    /**
     * @return list<array{level: string, message: string, context: array<mixed>}>
     */
    public function records(string $message): array
    {
        return array_values(array_filter($this->records, static fn (array $record): bool => $message === $record['message']));
    }

    public function reset(): void
    {
        $this->records = [];
    }
}
