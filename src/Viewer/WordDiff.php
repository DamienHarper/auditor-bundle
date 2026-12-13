<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Viewer;

use DH\AuditorBundle\Tests\Viewer\WordDiffTest;

/**
 * Word by word comparison of two texts, for the details of a long text change.
 *
 * The common start and end are set aside, then the rest is compared with Myers' algorithm, whose cost grows with the
 * number of differences rather than with the length of the texts. Texts longer than MAX_WORDS words, or with more than
 * MAX_EDITS differing tokens, give null: show the old and new texts instead.
 *
 * @see WordDiffTest
 */
final class WordDiff
{
    public const int MAX_WORDS = 2_000;

    /**
     * Largest number of tokens (words, spaces, punctuation marks) deleted or inserted: the comparison keeps a trace
     * that grows with the square of their number (about 4 MB and 10 ms at this limit).
     */
    public const int MAX_EDITS = 500;

    /**
     * @return null|list<array{0: 'delete'|'equal'|'insert', 1: string}> runs of text, in reading order
     */
    public static function diff(string $old, string $new): ?array
    {
        $a = self::tokens($old);
        $b = self::tokens($new);
        if (null === $a || null === $b || self::words($a) > self::MAX_WORDS || self::words($b) > self::MAX_WORDS) {
            return null;
        }

        $start = 0;
        while ($start < \count($a) && $start < \count($b) && $a[$start] === $b[$start]) {
            ++$start;
        }

        $end = 0;
        while ($end < \count($a) - $start && $end < \count($b) - $start && $a[\count($a) - 1 - $end] === $b[\count($b) - 1 - $end]) {
            ++$end;
        }

        $middle = self::myers(\array_slice($a, $start, \count($a) - $start - $end), \array_slice($b, $start, \count($b) - $start - $end));
        if (null === $middle) {
            return null;
        }

        $runs = [];
        foreach (\array_slice($a, 0, $start) as $token) {
            $runs[] = ['equal', $token];
        }

        array_push($runs, ...$middle);
        foreach (\array_slice($a, \count($a) - $end) as $token) {
            $runs[] = ['equal', $token];
        }

        return self::merge($runs);
    }

    /**
     * Words, the spaces between them and the punctuation marks, as separate tokens: a punctuation mark that follows a
     * word changes on its own ("mollitia." → "mollitia - Revised Edition" only deletes the full stop).
     *
     * @return null|list<string> null for a text that is not valid UTF-8
     */
    private static function tokens(string $text): ?array
    {
        if ('' === $text) {
            return [];
        }

        $tokens = preg_split('/(\s+|[^\p{L}\p{N}\s])/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

        return false === $tokens ? null : $tokens;
    }

    /**
     * Number of words among the tokens: spaces and punctuation marks do not count.
     *
     * @param list<string> $tokens
     */
    private static function words(array $tokens): int
    {
        return \count(array_filter($tokens, static fn (string $token): bool => 1 === preg_match('/[\p{L}\p{N}]/u', $token)));
    }

    /**
     * Shortest edit script from $a to $b (Myers, "An O(ND) Difference Algorithm and Its Variations", 1986), or null
     * beyond MAX_EDITS edits. The furthest point reached on each diagonal k = x - y is kept for every number d of
     * edits, as a list indexed by (k + d) / 2, then the path is walked back from the end.
     *
     * @param list<string> $a
     * @param list<string> $b
     *
     * @return null|list<array{0: 'delete'|'equal'|'insert', 1: string}>
     */
    private static function myers(array $a, array $b): ?array
    {
        $n = \count($a);
        $m = \count($b);

        /** @var list<list<int>> $trace furthest x on each diagonal, after d edits */
        $trace = [];
        $previous = [];
        for ($d = 0; $d <= $n + $m; ++$d) {
            if ($d > self::MAX_EDITS) {
                return null;
            }

            $current = [];
            for ($k = -$d, $i = 0; $k <= $d; $k += 2, ++$i) {
                if (0 === $d) {
                    $x = 0;
                } elseif ($k === -$d || ($k !== $d && $previous[$i - 1] < $previous[$i])) {
                    $x = $previous[$i];            // from the diagonal above: a token of $b inserted
                } else {
                    $x = $previous[$i - 1] + 1;    // from the diagonal below: a token of $a deleted
                }

                $y = $x - $k;
                while ($x < $n && $y < $m && $a[$x] === $b[$y]) {
                    ++$x;
                    ++$y;
                }

                $current[] = $x;
                if ($x >= $n && $y >= $m) {
                    $trace[] = $current;

                    return self::path($trace, $a, $b);
                }
            }

            $trace[] = $current;
            $previous = $current;
        }

        return null;    // not reached: n + m edits always lead to the end
    }

    /**
     * Walks a trace of myers() back from the end of both texts.
     *
     * @param list<list<int>> $trace
     * @param list<string>    $a
     * @param list<string>    $b
     *
     * @return list<array{0: 'delete'|'equal'|'insert', 1: string}>
     */
    private static function path(array $trace, array $a, array $b): array
    {
        $x = \count($a);
        $y = \count($b);
        $runs = [];
        for ($d = \count($trace) - 1; $d > 0; --$d) {
            $previous = $trace[$d - 1];
            $k = $x - $y;
            $i = intdiv($k + $d, 2);
            $inserted = $k === -$d || ($k !== $d && $previous[$i - 1] < $previous[$i]);
            $fromX = $inserted ? $previous[$i] : $previous[$i - 1];
            $fromY = $fromX - ($inserted ? $k + 1 : $k - 1);

            // the common tokens after the edit, then the edit
            $editX = $inserted ? $fromX : $fromX + 1;
            while ($x > $editX) {
                $runs[] = ['equal', $a[--$x]];
                --$y;
            }

            $runs[] = $inserted ? ['insert', $b[$fromY]] : ['delete', $a[$fromX]];
            $x = $fromX;
            $y = $fromY;
        }

        while ($x > 0) {
            $runs[] = ['equal', $a[--$x]];
        }

        return array_reverse($runs);
    }

    /**
     * Joins consecutive runs of the same kind; a space between two deleted (or inserted) words joins them, all the
     * deletions of a change coming before its insertions.
     *
     * @param list<array{0: 'delete'|'equal'|'insert', 1: string}> $runs
     *
     * @return list<array{0: 'delete'|'equal'|'insert', 1: string}>
     */
    private static function merge(array $runs): array
    {
        // a space that is the only common token between two changes belongs to the change
        $count = \count($runs);
        for ($index = 1; $index < $count - 1; ++$index) {
            if ('equal' === $runs[$index][0] && '' === mb_trim($runs[$index][1]) && 'equal' !== $runs[$index - 1][0] && 'equal' !== $runs[$index + 1][0]) {
                $runs[$index] = ['delete', $runs[$index][1]];
                array_splice($runs, $index + 1, 0, [['insert', $runs[$index][1]]]);
                ++$count;
                ++$index;
            }
        }

        // within a change, deletions first, then insertions
        $sorted = [];
        $deleted = [];
        $inserted = [];
        foreach ([...$runs, ['equal', '']] as [$kind, $text]) {
            if ('delete' === $kind) {
                $deleted[] = $text;

                continue;
            }

            if ('insert' === $kind) {
                $inserted[] = $text;

                continue;
            }

            if ([] !== $deleted) {
                $sorted[] = ['delete', implode('', $deleted)];
            }

            if ([] !== $inserted) {
                $sorted[] = ['insert', implode('', $inserted)];
            }

            $deleted = [];
            $inserted = [];
            if ('' !== $text) {
                $sorted[] = ['equal', $text];
            }
        }

        $merged = [];
        foreach ($sorted as $run) {
            $last = array_key_last($merged);
            if (null !== $last && $merged[$last][0] === $run[0]) {
                $merged[$last][1] .= $run[1];
            } else {
                $merged[] = $run;
            }
        }

        return $merged;
    }
}
