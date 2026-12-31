<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Twig;

use DH\Auditor\History\HistoryItem;
use DH\Auditor\Model\Entry;
use DH\AuditorBundle\History\Fragment;
use DH\AuditorBundle\History\Part\TextPart;
use DH\AuditorBundle\History\Phrase;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @internal
 */
#[Small]
final class HistoryHeadingTest extends KernelTestCase
{
    #[TestWith(['julie on post “Why audit?”: changed Title', 'on post “Why audit?”', true])]
    #[TestWith(['on post “Why audit?”: changed Title', 'on post “Why audit?”', false])]
    #[TestWith(['julie changed Title', null, true])]
    #[TestWith(['changed Title', null, false])]
    public function testItsPartsAreSeparatedBySpaces(string $expected, ?string $context, bool $showAuthor): void
    {
        $entry = Entry::fromArray([
            'type' => 'update',
            'transaction_id' => 'action-1',
            'created_at' => new \DateTimeImmutable(),
            'blame' => json_encode(['username' => 'julie'], JSON_THROW_ON_ERROR),
        ]);
        $phrase = static fn (string $text): Phrase => new Phrase([new Fragment([new TextPart($text)])]);

        $html = self::getContainer()->get('twig')->render('@DHAuditor/History/_heading.html.twig', [
            'row' => [
                'item' => new HistoryItem('action-1', [$entry]),
                'phrase' => $phrase('changed Title'),
                'context' => null === $context ? null : $phrase($context),
            ],
            'show_author' => $showAuthor,
        ]);

        $this->assertSame($expected, new Crawler($html)->text());
    }
}
