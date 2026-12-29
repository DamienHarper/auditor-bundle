<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Profiler;

use DH\AuditorBundle\Profiler\WriteStatement;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class WriteStatementTest extends TestCase
{
    #[TestWith(['INSERT INTO post (id) VALUES (1)', 'post'])]
    #[TestWith(['insert ignore into `Post` (id) values (1)', 'post'])]
    #[TestWith(['INSERT OR REPLACE INTO post (id) VALUES (1)', 'post'])]
    #[TestWith(['REPLACE INTO post (id) VALUES (1)', 'post'])]
    #[TestWith(["\n  UPDATE post\nSET title = ?", 'post'])]
    #[TestWith(['UPDATE ONLY "blog"."post" SET title = ?', 'blog.post'])]
    #[TestWith(['UPDATE `post` SET title = ?', 'post'])]
    #[TestWith(['UPDATE"post"SET title = ?', 'post'])]
    #[TestWith(['UPDATE [dbo].[post] SET title = ?', 'dbo.post'])]
    #[TestWith(['UPDATE only_post SET title = ?', 'only_post'])]
    #[TestWith(['DELETE FROM post WHERE id = 1', 'post'])]
    #[TestWith(['DELETE FROM ONLY post', 'post'])]
    #[TestWith(['DELETE FROM only', 'only'])]
    #[TestWith(['/* a comment */ DELETE FROM post', 'post'])]
    #[TestWith(['SELECT * FROM post', null])]
    #[TestWith(["SELECT 'UPDATE post SET title = 1'", null])]
    #[TestWith(['CREATE TABLE post (id INT)', null])]
    #[TestWith(['SAVEPOINT update_post', null])]
    #[TestWith(['', null])]
    public function testTable(string $sql, ?string $expected): void
    {
        $this->assertSame($expected, WriteStatement::table($sql));
    }

    #[TestWith(['INSERT INTO post (id) VALUES (1)', true])]
    #[TestWith(['/* a comment */ replace into post (id) values (1)', true])]
    #[TestWith(['UPDATE post SET title = ?', false])]
    #[TestWith(['DELETE FROM inserted', false])]
    public function testIsInsert(string $sql, bool $expected): void
    {
        $this->assertSame($expected, WriteStatement::isInsert($sql));
    }
}
