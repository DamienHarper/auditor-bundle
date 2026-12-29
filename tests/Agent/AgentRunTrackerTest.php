<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Agent;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;
use DH\AuditorBundle\Agent\AgentRunTracker;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Event\ToolCallsRequested;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * @internal
 */
#[Small]
final class AgentRunTrackerTest extends TestCase
{
    public function testEachCallHasTheRunAndTheContextOfItsRound(): void
    {
        $stack = new BlameContextStack();
        $tracker = new AgentRunTracker($stack);
        $context = new BlameContext('messenger', 'App\Message\Chat');
        $calls = [new ToolCall('call_1', 'a'), new ToolCall('call_2', 'b')];
        $other = new ToolCall('call_1', 'a');
        $messages = new MessageBag();

        $stack->run($context, static fn () => $tracker(new ToolCallsRequested($calls, [], $messages)));
        $tracker(new ToolCallsRequested([$other], [], new MessageBag()));

        $run = ['id' => $messages->getId()->toRfc4122(), 'context' => $context];
        $this->assertSame($run, $tracker->get($calls[0]));
        $this->assertSame($run, $tracker->get($calls[1]));
        $this->assertNotSame($run['id'], $tracker->get($other)['id'] ?? null, 'Another call with the same id (some models number them from 1) has its own run.');
        $this->assertNull($tracker->get($other)['context'] ?? null);
        $this->assertNull($tracker->get(new ToolCall('call_3', 'c')));
    }
}
