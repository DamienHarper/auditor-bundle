<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Viewer;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\TransactionSummary;
use DH\AuditorBundle\Viewer\ActionCursor;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class ActionCursorTest extends TestCase
{
    public function testATransactionGoesThroughTheCursor(): void
    {
        $createdAt = new \DateTimeImmutable('2030-01-02 10:00:00.123456', new \DateTimeZone('Europe/Paris'));
        $cursor = ActionCursor::encode(new TransactionSummary('01JABCDEFGHJKMNPQRSTVWXYZ0', null, null, $createdAt, 3));

        $this->assertSame($createdAt->format('U').'.123456~01JABCDEFGHJKMNPQRSTVWXYZ0', $cursor);

        $decoded = ActionCursor::decode($cursor, $this->query());
        $this->assertSame('01JABCDEFGHJKMNPQRSTVWXYZ0', $decoded->transactionId);
        $this->assertNull($decoded->entryId);
        $this->assertNull($decoded->table);
        $this->assertSame($createdAt->format('U.u'), $decoded->createdAt->format('U.u'), 'The same instant, to the microsecond.');
    }

    public function testAnEntryWithoutTransactionGoesThroughTheCursor(): void
    {
        $createdAt = new \DateTimeImmutable('2030-01-02 10:00:00');
        $cursor = ActionCursor::encode(new TransactionSummary(null, 42, 'comment_audit', $createdAt, 1));

        $this->assertSame($createdAt->format('U').'.000000~#42', $cursor);

        $decoded = ActionCursor::decode($cursor, $this->query());
        $this->assertNull($decoded->transactionId);
        $this->assertSame(42, $decoded->entryId);
        $this->assertSame('post_audit', $decoded->table, 'The entry belongs to the table of the query.');
    }

    #[DataProvider('provideInvalidCursorCases')]
    public function testInvalidCursor(string $cursor): void
    {
        $this->expectException(InvalidArgumentException::class);

        ActionCursor::decode($cursor, $this->query());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideInvalidCursorCases(): iterable
    {
        yield 'empty' => [''];

        yield 'no mark' => ['1893664800.000000'];

        yield 'no fraction' => ['1893664800~01JABC'];

        yield 'empty mark' => ['1893664800.000000~'];

        yield 'empty entry id' => ['1893664800.000000~#'];

        yield 'entry id too long' => ['1893664800.000000~#99999999999999999999'];

        yield 'entry id beyond PHP_INT_MAX' => ['1893664800.000000~#9999999999999999999'];

        yield 'trailing line feed' => ["1893664800.000000~01JABC\n"];

        yield 'quote' => ["1893664800.000000~01J'ABC"];
    }

    private function query(): Query
    {
        return new Query('post_audit', $this->createStub(Connection::class), 'UTC');
    }
}
