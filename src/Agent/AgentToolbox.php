<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Agent;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;
use DH\AuditorBundle\Tests\Agent\AgentToolboxTest;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * Attributes the changes made by the tools of a Symfony AI agent to it: each tool runs in an "agent" blame context
 * (`"via": {"type": "agent", "label": "support", "data": {"tool": "refund_order", "call": "…", "run": "…"}}`). The user
 * the agent acts for stays the blamed one. The arguments of the tools are not written.
 *
 * Decorates the services tagged "ai.toolbox" (see AttributeAgentToolsCompilerPass).
 *
 * @see AgentToolboxTest
 */
final readonly class AgentToolbox implements ToolboxInterface
{
    public function __construct(
        private ToolboxInterface $toolbox,
        private string $agent,
        private BlameContextStack $stack,
        private ?AgentRunTracker $tracker = null,
    ) {}

    public function getTools(): array
    {
        return $this->toolbox->getTools();
    }

    public function execute(ToolCall $toolCall): ToolResult
    {
        $run = $this->tracker?->get($toolCall);
        $context = BlameContext::agent(
            $this->agent,
            $toolCall->getName(),
            $toolCall->getId(),
            $run['id'] ?? null,
            // a tool may run in a fiber of its own, which does not see the contexts of the fiber of the agent
            $run['context'] ?? $this->stack->current(),
        );

        return $this->stack->run($context, fn (): ToolResult => $this->toolbox->execute($toolCall));
    }
}
