<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Agent;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;
use DH\AuditorBundle\Tests\Agent\AgentRunTrackerTest;
use Symfony\AI\Agent\Toolbox\Event\ToolCallsRequested;
use Symfony\AI\Platform\Event\InvocationEvent;
use Symfony\AI\Platform\Event\ModelRoutingEvent;
use Symfony\AI\Platform\Event\ResultConvertedEvent;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\AbstractStreamListener;
use Symfony\AI\Platform\Result\Stream\Delta\DeltaInterface;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\Stream\DeltaEvent;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;

/**
 * Remembers, for each tool call a model asks for, the conversation it belongs to (the run written in the audit
 * entries) and the blame context the agent runs in.
 *
 * Read from the events of the platform, the only ones that tell both the conversation and the tool calls with
 * symfony/ai-agent 1.0.0-BETA1, then from ToolCallsRequested when the agent has it: the same conversation, and the
 * calls that a listener of the application replaced.
 *
 * A call without them, such as one approved then executed by a later request, has no run.
 *
 * @see AgentRunTrackerTest
 */
final class AgentRunTracker
{
    /**
     * Before the listeners that replace the messages sent to the model.
     */
    public const int FIRST = 1_024;

    /**
     * After the listeners of the application, which may replace the messages, the result or the calls (an approval
     * policy).
     */
    public const int PRIORITY = -1_024;

    /**
     * @var \WeakMap<ToolCall, array{id: string, context: ?BlameContext, fiber: null|\WeakReference<\Fiber<mixed, mixed, mixed, mixed>>}>
     */
    private \WeakMap $runs;

    /**
     * Conversation of the messages given to the platform, by event, then by the messages that its listeners left.
     *
     * @var \WeakMap<InvocationEvent|MessageBag|ModelRoutingEvent, string>
     */
    private \WeakMap $conversations;

    public function __construct(private readonly BlameContextStack $stack)
    {
        $this->runs = new \WeakMap();
        $this->conversations = new \WeakMap();
    }

    public function __invoke(ToolCallsRequested $event): void
    {
        $this->remember($event->getToolCalls(), $event->getMessages()->getId()->toRfc4122());
    }

    /**
     * The messages of the agent, before a listener replaces them: the one of Symfony AI that renders the templates
     * makes a new MessageBag, whose id is another one, at each call of the model.
     */
    public function beforeListeners(InvocationEvent|ModelRoutingEvent $event): void
    {
        $messages = $event->getInput();
        if ($messages instanceof MessageBag) {
            $this->conversations[$event] = $this->conversationOf($messages);
        }
    }

    /**
     * The messages that go on to the model: those that ResultConvertedEvent gives back.
     */
    public function afterListeners(InvocationEvent|ModelRoutingEvent $event): void
    {
        $messages = $event->getInput();
        if ($messages instanceof MessageBag && isset($this->conversations[$event])) {
            $this->conversations[$messages] = $this->conversations[$event];
        }
    }

    public function onResultConverted(ResultConvertedEvent $event): void
    {
        $messages = $event->getInput();
        if (!$messages instanceof MessageBag) {
            return;
        }

        $run = $this->conversationOf($messages);
        $result = $event->getResult();

        if ($result instanceof StreamResult) {
            // the calls are known while the stream is read
            $result->addListener(new class(fn (array $toolCalls) => $this->remember($toolCalls, $run)) extends AbstractStreamListener {
                /**
                 * @param \Closure(array<ToolCall>): void $remember
                 */
                public function __construct(private readonly \Closure $remember) {}

                public function onDelta(DeltaEvent $event): void
                {
                    $delta = $event->getDelta();
                    if ($delta instanceof \Generator) {
                        // a listener put several deltas in the place of one
                        $event->setDelta($this->readAll($delta));
                    } else {
                        $this->read($delta);
                    }
                }

                /**
                 * @param \Generator<DeltaInterface> $deltas
                 *
                 * @return \Generator<DeltaInterface>
                 */
                private function readAll(\Generator $deltas): \Generator
                {
                    foreach ($deltas as $delta) {
                        $this->read($delta);

                        yield $delta;
                    }
                }

                private function read(DeltaInterface $delta): void
                {
                    if ($delta instanceof ToolCallComplete) {
                        ($this->remember)($delta->getToolCalls());
                    }
                }
            });

            return;
        }

        $this->remember($this->toolCalls($result), $run);
    }

    /**
     * The context is the one of the agent when the tool runs in another fiber, which does not see it. In the same one,
     * it is the current context: something may have been pushed around the tool since the answer of the model.
     *
     * @return null|array{id: string, context: ?BlameContext}
     */
    public function get(ToolCall $toolCall): ?array
    {
        $run = $this->runs[$toolCall] ?? null;
        if (null === $run) {
            return null;
        }

        return ['id' => $run['id'], 'context' => $run['fiber']?->get() === \Fiber::getCurrent() ? $this->stack->current() : $run['context']];
    }

    /**
     * @param array<ToolCall> $toolCalls
     */
    private function remember(array $toolCalls, string $run): void
    {
        /** @var null|\Fiber<mixed, mixed, mixed, mixed> $fiber */
        $fiber = \Fiber::getCurrent();
        $origin = ['id' => $run, 'context' => $this->stack->current(), 'fiber' => $fiber instanceof \Fiber ? \WeakReference::create($fiber) : null];
        foreach ($toolCalls as $toolCall) {
            $this->runs[$toolCall] = $origin;
        }
    }

    private function conversationOf(MessageBag $messages): string
    {
        return $this->conversations[$messages] ?? $messages->getId()->toRfc4122();
    }

    /**
     * @return array<ToolCall>
     */
    private function toolCalls(ResultInterface $result): array
    {
        if ($result instanceof MultiPartResult) {
            $result = $result->asToolCallResult();
        }

        return $result instanceof ToolCallResult ? $result->getContent() : [];
    }
}
