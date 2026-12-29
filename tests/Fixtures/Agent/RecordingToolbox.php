<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Fixtures\Agent;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * Records the blame context its tools run in.
 */
final class RecordingToolbox implements ToolboxInterface
{
    /**
     * @var array<string, null|BlameContext> by tool call id
     */
    public array $contexts = [];

    public function __construct(private readonly BlameContextStack $stack, private readonly ?\Closure $tool = null) {}

    public function getTools(): array
    {
        return [];
    }

    public function execute(ToolCall $toolCall): ToolResult
    {
        $this->contexts[$toolCall->getId()] = $this->stack->current();

        return new ToolResult($toolCall, $this->tool instanceof \Closure ? ($this->tool)($toolCall) : 'done');
    }
}
