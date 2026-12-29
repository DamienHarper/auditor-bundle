<?php

declare(strict_types=1);

namespace Symfony\AI\Agent\Toolbox\Event;

use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * The part of the event of symfony/ai-agent that the bundle reads. The event comes with the version after
 * 1.0.0-BETA1: remove this file (tests/bootstrap.php, phpstan.neon) once it is the lowest version installed.
 */
final readonly class ToolCallsRequested
{
    /**
     * @param list<ToolCall>       $toolCalls
     * @param array<string, mixed> $definitions
     */
    public function __construct(private array $toolCalls, private array $definitions, private MessageBag $messages, private ?string $agentName = null) {}

    /**
     * @return list<ToolCall>
     */
    public function getToolCalls(): array
    {
        return $this->toolCalls;
    }

    /**
     * @return array<string, mixed>
     */
    public function getDefinitions(): array
    {
        return $this->definitions;
    }

    public function getMessages(): MessageBag
    {
        return $this->messages;
    }

    public function getAgentName(): ?string
    {
        return $this->agentName;
    }
}
