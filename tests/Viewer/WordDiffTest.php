<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Viewer;

use DH\AuditorBundle\Viewer\WordDiff;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class WordDiffTest extends TestCase
{
    /**
     * @param list<array{0: string, 1: string}> $expected
     */
    #[DataProvider('provideDiffCases')]
    public function testDiff(string $old, string $new, array $expected): void
    {
        $this->assertSame($expected, WordDiff::diff($old, $new));
    }

    /**
     * @return iterable<string, array{string, string, list<array{0: string, 1: string}>}>
     */
    public static function provideDiffCases(): iterable
    {
        yield 'words added before a punctuation mark' => ['Why audit?', 'Why audit your entities?', [['equal', 'Why audit'], ['insert', ' your entities'], ['equal', '?']]];

        yield 'punctuation apart from the word it follows' => [
            'Aut adipisci mollitia.',
            'Aut adipisci mollitia - Revised Edition',
            [['equal', 'Aut adipisci mollitia'], ['delete', '.'], ['insert', ' - Revised Edition']],
        ];

        yield 'punctuation changed' => ['Hello, world', 'Hello; world', [['equal', 'Hello'], ['delete', ','], ['insert', ';'], ['equal', ' world']]];

        yield 'apostrophe' => ["Filomena Welch's comment", "Filomena Welsh's comment", [['equal', 'Filomena '], ['delete', 'Welch'], ['insert', 'Welsh'], ['equal', "'s comment"]]];

        yield 'word replaced' => ['the cat sat', 'the dog sat', [['equal', 'the '], ['delete', 'cat'], ['insert', 'dog'], ['equal', ' sat']]];

        yield 'same' => ['same text', 'same text', [['equal', 'same text']]];

        yield 'from empty' => ['', 'new text', [['insert', 'new text']]];

        yield 'to empty' => ['old text', '', [['delete', 'old text']]];

        yield 'line breaks kept' => ["a\nb", "a\nc", [['equal', "a\n"], ['delete', 'b'], ['insert', 'c']]];
    }

    public function testTooLongToCompare(): void
    {
        $max = implode(' ', range(1, WordDiff::MAX_WORDS));
        $long = $max.' x';

        $this->assertNotNull(WordDiff::diff($max, $max.'!'), 'MAX_WORDS words are compared.');
        $this->assertNull(WordDiff::diff($long, $max), 'Beyond the limit, old and new are shown without diff.');
        $this->assertNull(WordDiff::diff($max, $long), 'Either of them.');
    }

    public function testInvalidUtf8(): void
    {
        $this->assertNull(WordDiff::diff("caf\xE9", 'café'), 'Not compared: old and new are shown instead.');
    }

    public function testTooManyDifferencesToCompare(): void
    {
        // each word replaced is a deletion and an insertion, the spaces stay
        $words = intdiv(WordDiff::MAX_EDITS, 2);
        $old = implode(' ', \array_map(static fn (int $i): string => 'a'.$i, range(1, $words)));
        $new = implode(' ', \array_map(static fn (int $i): string => 'b'.$i, range(1, $words)));
        $this->assertNotNull(WordDiff::diff($old, $new), 'MAX_EDITS edits are compared.');

        $this->assertNull(WordDiff::diff($old, $new.'!'), 'One more edit: within the word limit, but too different to compare.');
    }

    public function testLongTextsWithChangesSpreadOver(): void
    {
        $old = \array_map(static fn (int $i): string => 'w'.($i % 37), range(1, WordDiff::MAX_WORDS));
        $new = $old;
        for ($i = 0; $i < \count($new); $i += 10) {
            $new[$i] = 'changed';
        }

        $runs = WordDiff::diff(implode(' ', $old), implode(' ', $new));

        $this->assertNotNull($runs, 'A text of MAX_WORDS words with one word in ten changed is compared.');
        $this->assertSame(implode(' ', $old), $this->side($runs, 'insert'));
        $this->assertSame(implode(' ', $new), $this->side($runs, 'delete'));
    }

    /**
     * The edit script of the differing parts is a shortest one: it keeps as many tokens as their longest common
     * subsequence, and gives back both texts.
     */
    public function testTheEditScriptKeepsTheLongestCommonSubsequence(): void
    {
        $myers = new \ReflectionMethod(WordDiff::class, 'myers');
        mt_srand(42);
        $alphabet = ['a', 'b', 'c', 'd'];
        for ($case = 0; $case < 500; ++$case) {
            $old = \array_map(static fn (): string => $alphabet[mt_rand(0, 3)], array_fill(0, mt_rand(0, 14), null));
            $new = \array_map(static fn (): string => $alphabet[mt_rand(0, 3)], array_fill(0, mt_rand(0, 14), null));

            /** @var list<array{0: string, 1: string}> $runs */
            $runs = $myers->invoke(null, $old, $new);

            $message = implode('', $old).' → '.implode('', $new);
            $this->assertSame(implode('', $old), $this->side($runs, 'insert'), $message);
            $this->assertSame(implode('', $new), $this->side($runs, 'delete'), $message);
            $this->assertCount($this->lcs($old, $new), array_filter($runs, static fn (array $run): bool => 'equal' === $run[0]), $message);
        }
    }

    /**
     * One side of a diff: the runs of the other kind left out.
     *
     * @param list<array{0: string, 1: string}> $runs
     */
    private function side(array $runs, string $without): string
    {
        return implode('', \array_map(static fn (array $run): string => $run[1], array_filter($runs, static fn (array $run): bool => $without !== $run[0])));
    }

    /**
     * Length of the longest common subsequence of two lists of words.
     *
     * @param list<string> $a
     * @param list<string> $b
     */
    private function lcs(array $a, array $b): int
    {
        $lengths = array_fill(0, \count($a) + 1, array_fill(0, \count($b) + 1, 0));
        foreach ($a as $i => $word) {
            foreach ($b as $j => $other) {
                $lengths[$i + 1][$j + 1] = $word === $other ? $lengths[$i][$j] + 1 : max($lengths[$i][$j + 1], $lengths[$i + 1][$j]);
            }
        }

        return $lengths[\count($a)][\count($b)];
    }
}
