<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Agent;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;
use DH\Auditor\User\User;
use DH\AuditorBundle\Agent\AgentRunTracker;
use DH\AuditorBundle\Agent\AgentToolbox;
use DH\AuditorBundle\Tests\Fixtures\Agent\RecordingToolbox;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Event\ToolCallsRequested;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * @internal
 */
#[Small]
final class AgentToolboxTest extends TestCase
{
    private BlameContextStack $stack;

    private AgentRunTracker $tracker;

    protected function setUp(): void
    {
        $this->stack = new BlameContextStack();
        $this->tracker = new AgentRunTracker($this->stack);
    }

    public function testAToolRunsInTheContextOfItsAgent(): void
    {
        $messages = $this->messages();
        $call = $this->requested(new ToolCall('call_1', 'refund_order', ['iban' => 'FR76']), $messages);
        $inner = new RecordingToolbox($this->stack);

        $result = new AgentToolbox($inner, 'support', $this->stack, $this->tracker)->execute($call);

        $this->assertSame('done', $result->getResult());
        $this->assertSame(
            ['type' => 'agent', 'label' => 'support', 'data' => ['tool' => 'refund_order', 'call' => 'call_1', 'run' => $messages->getId()->toRfc4122()]],
            $inner->contexts['call_1']?->toArray(),
            'The arguments of the tool are not written.',
        );
        $this->assertNull($inner->contexts['call_1']->user, 'The user of the user provider stays blamed.');
        $this->assertTrue($this->stack->isEmpty());
    }

    public function testTheContextIsPoppedWhenTheToolFails(): void
    {
        $inner = new RecordingToolbox($this->stack, static fn (): never => throw new \RuntimeException('No such order.'));

        try {
            new AgentToolbox($inner, 'support', $this->stack)->execute(new ToolCall('call_1', 'refund_order'));
            $this->fail('The failure of the tool is not hidden.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('No such order.', $exception->getMessage());
        }

        $this->assertTrue($this->stack->isEmpty());
    }

    public function testACallThatWasNotTrackedHasNoRun(): void
    {
        $inner = new RecordingToolbox($this->stack);
        $context = new BlameContext('messenger', 'App\Message\Chat', [], new User('3', 'carol'));

        $this->stack->run($context, fn (): mixed => new AgentToolbox($inner, 'support', $this->stack, $this->tracker)->execute(new ToolCall('call_1', 'refund_order')));

        $this->assertSame(['tool' => 'refund_order', 'call' => 'call_1'], $inner->contexts['call_1']?->data);
        $this->assertSame('carol', $inner->contexts['call_1']->user?->username, 'The user of the enclosing context stays blamed.');
    }

    /**
     * FiberToolExecutor starts a fiber per tool, from the fiber of the agent when it runs in one.
     */
    public function testAToolInAFiberKeepsTheUserOfTheAgent(): void
    {
        $inner = new RecordingToolbox($this->stack);
        $toolbox = new AgentToolbox($inner, 'support', $this->stack, $this->tracker);

        $agent = new \Fiber(fn (): mixed => $this->stack->run(new BlameContext('messenger', 'App\Message\Chat', [], new User('3', 'carol')), function () use ($toolbox): void {
            $call = $this->requested(new ToolCall('call_1', 'refund_order'), $this->messages());
            new \Fiber(static fn (): mixed => $toolbox->execute($call))->start();
        }));
        $agent->start();

        $this->assertSame('carol', $inner->contexts['call_1']?->user?->username);
    }

    public function testASubagentKeepsTheRunOfTheFirstAgent(): void
    {
        $messages = $this->messages();
        $inner = new RecordingToolbox($this->stack);
        $subagent = new AgentToolbox($inner, 'billing', $this->stack, $this->tracker);
        $agent = new AgentToolbox(new RecordingToolbox($this->stack, function () use ($subagent): string {
            $subagent->execute($this->requested(new ToolCall('call_2', 'refund_order'), $this->messages()));

            return 'refunded';
        }), 'support', $this->stack, $this->tracker);

        $agent->execute($this->requested(new ToolCall('call_1', 'ask_billing'), $messages));

        $this->assertSame('billing', $inner->contexts['call_2']?->label);
        $this->assertSame(['tool' => 'refund_order', 'call' => 'call_2', 'run' => $messages->getId()->toRfc4122()], $inner->contexts['call_2']->data);
    }

    public function testTheToolsAreThoseOfTheToolbox(): void
    {
        $inner = new RecordingToolbox($this->stack);

        $this->assertSame($inner->getTools(), new AgentToolbox($inner, 'support', $this->stack)->getTools());
    }

    private function messages(): MessageBag
    {
        return new MessageBag(Message::ofUser('Refund my order.'));
    }

    private function requested(ToolCall $call, MessageBag $messages): ToolCall
    {
        ($this->tracker)(new ToolCallsRequested([$call], [], $messages, 'support'));

        return $call;
    }
}
