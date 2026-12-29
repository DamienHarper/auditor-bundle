<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Mcp;

use DH\Auditor\History\HistoryItem;
use DH\Auditor\Mcp\Options;
use DH\Auditor\Mcp\Output\HistoryDescriberInterface;
use DH\AuditorBundle\History\HistoryPhraser;
use DH\AuditorBundle\Tests\Mcp\PhraserHistoryDescriberTest;

/**
 * Tells an action of the MCP tool results with the phrases of the viewer: translated, with the field labels and the
 * change describers of the application.
 *
 * "2026-12-01 10:00:00 UTC · alice · changed Title from “Hello” to “Hello world”"
 *
 * @see PhraserHistoryDescriberTest
 */
final readonly class PhraserHistoryDescriber implements HistoryDescriberInterface
{
    public function __construct(
        private HistoryPhraser $phraser,
        private Options $options,
    ) {}

    public function describe(HistoryItem $item): string
    {
        return \sprintf('%s · %s · %s', $item->createdAt->format('Y-m-d H:i:s T'), $this->author($item), (string) $this->phraser->phrase($item));
    }

    /**
     * The author of the phrases, unless user names are hidden: the name resolver of the application could give it back.
     */
    private function author(HistoryItem $item): string
    {
        if ($this->options->exposeUsername) {
            return $this->phraser->author($item);
        }

        return $this->phraser->author($item, null === $item->userId || '' === $item->userId ? null : 'user #'.$item->userId);
    }
}
