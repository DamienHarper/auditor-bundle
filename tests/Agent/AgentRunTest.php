<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Agent;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;
use DH\Auditor\User\User;
use DH\AuditorBundle\Agent\AgentRunTracker;
use DH\AuditorBundle\Agent\AgentToolbox;
use DH\AuditorBundle\Tests\Fixtures\Agent\RecordingToolbox;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\Toolbox\FiberToolExecutor;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolExecutorInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Event\InvocationEvent;
use Symfony\AI\Platform\Event\ModelRoutingEvent;
use Symfony\AI\Platform\Event\ResultConvertedEvent;
use Symfony\AI\Platform\EventListener\TemplateRendererListener;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\TemplateRenderer\StringTemplateRenderer;
use Symfony\AI\Platform\Message\TemplateRenderer\TemplateRendererRegistry;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\AbstractStreamListener;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\Stream\DeltaEvent;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * The run with the agent of the installed symfony/ai-agent (from 1.0.0-BETA1, whose agent dispatches no
 * ToolCallsRequested), on a platform whose answers are written in the test.
 *
 * @internal
 */
#[Small]
final class AgentRunTest extends TestCase
{
    private BlameContextStack $stack;

    private AgentRunTracker $tracker;

    private EventDispatcher $dispatcher;

    protected function setUp(): void
    {
        $this->stack = new BlameContextStack();
        $this->tracker = new AgentRunTracker($this->stack);
        $this->dispatcher = new EventDispatcher();
        foreach ([ModelRoutingEvent::class, InvocationEvent::class] as $event) {
            $this->dispatcher->addListener($event, $this->tracker->beforeListeners(...), AgentRunTracker::FIRST);
            $this->dispatcher->addListener($event, $this->tracker->afterListeners(...), AgentRunTracker::PRIORITY);
        }

        $this->dispatcher->addListener(ResultConvertedEvent::class, $this->tracker->onResultConverted(...), AgentRunTracker::PRIORITY);
        // always there with the Symfony AI bundle: gives the model a new MessageBag, with another id, at each call
        $this->dispatcher->addSubscriber(new TemplateRendererListener(new TemplateRendererRegistry([new StringTemplateRenderer()])));
    }

    /**
     * @param \Closure(list<ToolCall>): ResultInterface $answer
     */
    #[DataProvider('provideTheCallsOfAConversationShareItsRunCases')]
    public function testTheCallsOfAConversationShareItsRun(\Closure $answer, bool $stream): void
    {
        $inner = new RecordingToolbox($this->stack);
        $agent = $this->agent('support', $inner, $this->platform([
            $answer([new ToolCall('call_1', 'a'), new ToolCall('call_2', 'b')]),
            $answer([new ToolCall('call_3', 'a')]),
            $stream ? new StreamResult((static fn (): \Generator => yield new TextDelta('Done.'))()) : new TextResult('Done.'),
            $answer([new ToolCall('call_4', 'a')]),
            new TextResult('Done.'),
        ]));
        $messages = new MessageBag(Message::ofUser('Refund my orders.'));

        $content = $agent->call($messages, ['stream' => $stream])->getContent();
        $this->assertStringEndsWith('Done.', $stream ? implode('', \array_map(static fn (mixed $delta): string => (string) $delta, iterator_to_array($content, false))) : $content);
        $agent->call('Another question.')->getContent();

        $run = $messages->getId()->toRfc4122();
        $this->assertSame([$run, $run, $run], [$this->runOf($inner, 'call_1'), $this->runOf($inner, 'call_2'), $this->runOf($inner, 'call_3')]);
        $this->assertNotNull($this->runOf($inner, 'call_4'));
        $this->assertNotSame($run, $this->runOf($inner, 'call_4'), 'Another conversation has its own run.');
    }

    /**
     * @return iterable<string, array{\Closure(list<ToolCall>): ResultInterface, bool}>
     */
    public static function provideTheCallsOfAConversationShareItsRunCases(): iterable
    {
        yield 'tool calls' => [static fn (array $calls): ResultInterface => new ToolCallResult($calls), false];

        yield 'text and tool calls' => [static fn (array $calls): ResultInterface => new MultiPartResult([new TextResult('Let me see.'), new ToolCallResult($calls)]), false];

        yield 'streamed' => [static fn (array $calls): ResultInterface => new StreamResult((static function () use ($calls): \Generator {
            yield new TextDelta('Let me see.');

            yield new ToolCallComplete($calls);
        })()), true];
    }

    public function testTheToolsOfASubagentKeepTheRunOfTheFirstAgent(): void
    {
        $inner = new RecordingToolbox($this->stack);
        $billing = $this->agent('billing', $inner, $this->platform([
            new ToolCallResult([new ToolCall('call_2', 'refund_order')]),
            new TextResult('Refunded.'),
        ]));
        $outer = new RecordingToolbox($this->stack, static fn (ToolCall $call): mixed => 'ask_billing' === $call->getName() ? $billing->call('Refund it.')->getContent() : 'done');
        $support = $this->agent('support', $outer, $this->platform([
            new ToolCallResult([new ToolCall('call_1', 'ask_billing')]),
            new ToolCallResult([new ToolCall('call_3', 'send_email')]),
            new TextResult('Done.'),
        ]));
        $messages = new MessageBag(Message::ofUser('Refund my order.'));

        $support->call($messages)->getContent();

        $run = $messages->getId()->toRfc4122();
        $this->assertSame('billing', $inner->contexts['call_2']?->label);
        $this->assertSame([$run, $run, $run], [$this->runOf($outer, 'call_1'), $this->runOf($inner, 'call_2'), $this->runOf($outer, 'call_3')]);
    }

    public function testToolsInFibersKeepTheRunAndTheUserOfTheAgent(): void
    {
        $inner = new RecordingToolbox($this->stack);
        $agent = $this->agent('support', $inner, $this->platform([
            new ToolCallResult([new ToolCall('call_1', 'a'), new ToolCall('call_2', 'b')]),
            new TextResult('Done.'),
        ]), true);
        $messages = new MessageBag(Message::ofUser('Refund my orders.'));

        $this->stack->run(new BlameContext('messenger', 'App\Message\Chat', [], new User('3', 'carol')), static fn (): mixed => $agent->call($messages)->getContent());

        foreach (['call_1', 'call_2'] as $call) {
            $this->assertSame($messages->getId()->toRfc4122(), $this->runOf($inner, $call));
            $this->assertSame('carol', $inner->contexts[$call]?->user?->username);
        }
    }

    public function testMessagesReplacedWhileTheModelIsChosenKeepTheRun(): void
    {
        $this->dispatcher->addListener(ModelRoutingEvent::class, static function (ModelRoutingEvent $event): void {
            $messages = $event->getInput();
            if ($messages instanceof MessageBag) {
                $event->setInput(new MessageBag(...$messages->getMessages()));
            }
        });
        $inner = new RecordingToolbox($this->stack);
        $agent = $this->agent('support', $inner, $this->platform([
            new ToolCallResult([new ToolCall('call_1', 'a')]),
            new ToolCallResult([new ToolCall('call_2', 'b')]),
            new TextResult('Done.'),
        ]));
        $messages = new MessageBag(Message::ofUser('Refund my orders.'));

        $agent->call($messages)->getContent();

        $run = $messages->getId()->toRfc4122();
        $this->assertSame([$run, $run], [$this->runOf($inner, 'call_1'), $this->runOf($inner, 'call_2')]);
    }

    public function testStreamedCallsThatAListenerPutAmongOtherDeltasHaveTheRun(): void
    {
        $this->dispatcher->addListener(ResultConvertedEvent::class, static function (ResultConvertedEvent $event): void {
            $result = $event->getResult();
            if ($result instanceof StreamResult) {
                $result->addListener(new class extends AbstractStreamListener {
                    public function onDelta(DeltaEvent $event): void
                    {
                        $delta = $event->getDelta();
                        if ($delta instanceof ToolCallComplete) {
                            $event->setDelta((static function () use ($delta): \Generator {
                                yield new TextDelta('One moment.');

                                yield $delta;
                            })());
                        }
                    }
                });
            }
        });
        $inner = new RecordingToolbox($this->stack);
        $agent = $this->agent('support', $inner, $this->platform([
            new StreamResult((static fn (): \Generator => yield new ToolCallComplete([new ToolCall('call_1', 'a')]))()),
            new StreamResult((static fn (): \Generator => yield new TextDelta('Done.'))()),
        ]));
        $messages = new MessageBag(Message::ofUser('Refund my order.'));

        $deltas = iterator_to_array($agent->call($messages, ['stream' => true])->getContent(), false);

        $this->assertSame(['One moment.', 'Done.'], \array_map(static fn (mixed $delta): string => (string) $delta, $deltas));
        $this->assertSame($messages->getId()->toRfc4122(), $this->runOf($inner, 'call_1'));
    }

    /**
     * What the application pushes around the tools, after the answer of the model, is closer to the change.
     */
    public function testAContextPushedAroundAToolIsKept(): void
    {
        $inner = new RecordingToolbox($this->stack);
        $toolbox = new AgentToolbox($inner, 'support', $this->stack, $this->tracker);
        $executor = new readonly class($this->stack, $toolbox) implements ToolExecutorInterface {
            public function __construct(private BlameContextStack $stack, private ToolboxInterface $toolbox) {}

            public function execute(array $toolCalls): \Generator
            {
                yield from [];

                return \array_map(fn (ToolCall $call): ToolResult => $this->stack->run(new BlameContext('token', 'api', [], new User('4', 'bob')), fn (): ToolResult => $this->toolbox->execute($call)), $toolCalls);
            }
        };
        $agent = new Agent($this->platform([new ToolCallResult([new ToolCall('call_1', 'a')]), new TextResult('Done.')]), 'gpt', toolbox: $toolbox, toolExecutor: $executor);
        $messages = new MessageBag(Message::ofUser('Refund my order.'));

        $this->stack->run(new BlameContext('messenger', 'App\Message\Chat', [], new User('3', 'carol')), static fn (): mixed => $agent->call($messages)->getContent());

        $this->assertSame('bob', $inner->contexts['call_1']?->user?->username);
        $this->assertSame($messages->getId()->toRfc4122(), $this->runOf($inner, 'call_1'));
    }

    private function agent(string $name, RecordingToolbox $toolbox, PlatformInterface $platform, bool $fibers = false): Agent
    {
        $toolbox = new AgentToolbox($toolbox, $name, $this->stack, $this->tracker);

        return new Agent($platform, 'gpt', name: $name, toolbox: $toolbox, toolExecutor: $fibers ? new FiberToolExecutor($toolbox) : null, eventDispatcher: $this->dispatcher);
    }

    /**
     * @param list<ResultInterface> $answers one per call of the model
     */
    private function platform(array $answers): PlatformInterface
    {
        return MockPlatformFactory::createPlatform(static function () use (&$answers): ResultInterface {
            return array_shift($answers) ?? throw new \LogicException('No answer left.');
        }, eventDispatcher: $this->dispatcher);
    }

    private function runOf(RecordingToolbox $toolbox, string $call): ?string
    {
        $run = $toolbox->contexts[$call]?->data['run'] ?? null;

        return \is_string($run) ? $run : null;
    }
}
