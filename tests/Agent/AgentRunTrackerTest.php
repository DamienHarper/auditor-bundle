<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Agent;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;
use DH\AuditorBundle\Agent\AgentRunTracker;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Event\ToolCallsRequested;
use Symfony\AI\Platform\Event\InvocationEvent;
use Symfony\AI\Platform\Event\ResultConvertedEvent;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;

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
        $fiber = new \Fiber(static fn (): array => \array_map($tracker->get(...), $calls));
        $fiber->start();
        $this->assertSame([$run, $run], $fiber->getReturn(), 'A tool in a fiber does not see the context of the agent.');
        $this->assertNotSame($run['id'], $tracker->get($other)['id'] ?? null, 'Another call with the same id (some models number them from 1) has its own run.');
        $this->assertNull($tracker->get($other)['context'] ?? null);
        $this->assertNull($tracker->get(new ToolCall('call_3', 'c')));
    }

    /**
     * A version of symfony/ai-agent that dispatches both events: the calls of ToolCallsRequested are the ones executed.
     */
    public function testTheCallsThatAListenerReplacedHaveTheSameRun(): void
    {
        $tracker = new AgentRunTracker(new BlameContextStack());
        $asked = new ToolCall('call_1', 'a', ['id' => 1]);
        $executed = new ToolCall('call_1', 'a', ['id' => 2]);
        $messages = new MessageBag();

        $tracker->onResultConverted(new ResultConvertedEvent(new Model('gpt'), new ToolCallResult([$asked]), [], $messages));
        $tracker(new ToolCallsRequested([$executed], [], $messages));

        $this->assertSame($messages->getId()->toRfc4122(), $tracker->get($asked)['id'] ?? null);
        $this->assertSame($tracker->get($asked), $tracker->get($executed));
    }

    public function testAnInputWithoutConversationHasNoRun(): void
    {
        $tracker = new AgentRunTracker(new BlameContextStack());
        $call = new ToolCall('call_1', 'a');
        $invocation = new InvocationEvent(new Model('gpt'), 'Refund my order.');

        $tracker->beforeListeners($invocation);
        $tracker->afterListeners($invocation);
        $tracker->onResultConverted(new ResultConvertedEvent(new Model('gpt'), new ToolCallResult([$call]), [], 'Refund my order.'));

        $this->assertNull($tracker->get($call));
    }
}
