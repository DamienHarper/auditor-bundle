<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Agent;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;
use DH\AuditorBundle\Tests\Agent\AgentRunTrackerTest;
use Symfony\AI\Agent\Toolbox\Event\ToolCallsRequested;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * Remembers, for each tool call a model asks for, the conversation it belongs to (the run written in the audit
 * entries) and the blame context the agent runs in.
 *
 * A call without them, such as one approved then executed by a later request, has no run.
 *
 * @see AgentRunTrackerTest
 */
final class AgentRunTracker
{
    /**
     * After the listeners of the application, which may replace the calls (an approval policy).
     */
    public const int PRIORITY = -1_024;

    /**
     * @var \WeakMap<ToolCall, array{id: string, context: ?BlameContext}>
     */
    private \WeakMap $runs;

    public function __construct(private readonly BlameContextStack $stack)
    {
        $this->runs = new \WeakMap();
    }

    public function __invoke(ToolCallsRequested $event): void
    {
        $run = ['id' => $event->getMessages()->getId()->toRfc4122(), 'context' => $this->stack->current()];
        foreach ($event->getToolCalls() as $toolCall) {
            $this->runs[$toolCall] = $run;
        }
    }

    /**
     * @return null|array{id: string, context: ?BlameContext}
     */
    public function get(ToolCall $toolCall): ?array
    {
        return $this->runs[$toolCall] ?? null;
    }
}
