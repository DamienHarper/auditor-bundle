<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Viewer;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\TransactionSummary;

/**
 * Cursor of a list of actions read with Query::transactionsAfter(), as it goes in the query string of the "older
 * actions" link: the date of the last action listed (Unix time with microseconds), then its transaction id, or "#" and
 * the id of its entry when it has none.
 */
final class ActionCursor
{
    private const string PATTERN = '/^(\d{1,12}\.\d{6})~(?:#(\d{1,19})|([0-9A-Za-z_.:-]{1,64}))$/D';

    public static function encode(TransactionSummary $transaction): string
    {
        $mark = $transaction->transactionId ?? '#'.$transaction->entryId;

        return $transaction->createdAt->format('U.u').'~'.$mark;
    }

    /**
     * The transaction a cursor stands after, in the audit table of $query.
     *
     * @throws InvalidArgumentException when the cursor is malformed
     */
    public static function decode(string $cursor, Query $query): TransactionSummary
    {
        if (1 !== preg_match(self::PATTERN, $cursor, $matches, PREG_UNMATCHED_AS_NULL)) {
            throw new InvalidArgumentException(\sprintf('Invalid cursor "%s".', $cursor));
        }

        $createdAt = \DateTimeImmutable::createFromFormat('U.u', (string) $matches[1]);
        if (!$createdAt instanceof \DateTimeImmutable) {
            throw new InvalidArgumentException(\sprintf('Invalid cursor "%s".', $cursor));
        }

        $entryId = null === $matches[2] ? null : filter_var($matches[2], FILTER_VALIDATE_INT);
        if (false === $entryId) {
            throw new InvalidArgumentException(\sprintf('Invalid cursor "%s".', $cursor));
        }

        return new TransactionSummary(
            $matches[3],
            $entryId,
            null === $entryId ? null : $query->getTable(),
            $createdAt,
            0,
        );
    }
}
