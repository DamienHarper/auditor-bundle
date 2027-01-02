<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\History;

use DH\AuditorBundle\History\Fragment;
use DH\AuditorBundle\History\Phrase;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class PhraseTest extends TestCase
{
    public function testSlicesOfAPhrase(): void
    {
        $phrase = new Phrase([Fragment::of(['a']), Fragment::of(['b']), Fragment::of(['c']), Fragment::of(['d'])], null, ', ', ' and ');

        $this->assertSame('a, b, c and d', (string) $phrase);
        $this->assertSame('a, b', $this->text($phrase->getPartsOf(0, 2)), 'Inside the phrase, the separator.');
        $this->assertSame(', c and d', $this->text($phrase->getPartsOf(2)), 'Each fragment keeps the separator before it.');
        $this->assertSame(' and d', $this->text($phrase->getPartsOf(3)));
        $this->assertSame('', $this->text($phrase->getPartsOf(4)));
        $this->assertSame($this->text($phrase->getParts()), $this->text($phrase->getPartsOf(0)));
        $this->assertCount(\count($phrase->getParts()), $phrase->getPartsOf(0));
    }

    /**
     * @param list<\Stringable> $parts
     */
    private function text(array $parts): string
    {
        return implode('', \array_map(\strval(...), $parts));
    }
}
