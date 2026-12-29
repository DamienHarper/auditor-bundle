<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Profiler;

use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\UnauditableQueryException;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use DH\AuditorBundle\Profiler\ChangeRecorder;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\Small;

/**
 * The panel with `direct_queries: 'audit'`.
 *
 * @internal
 */
#[Small]
final class DirectQueriesPanelTest extends ProfilerTestCase
{
    protected const string ENVIRONMENT = 'profiler_audit';

    public function testTheDirectQueriesAuditedAreToldApart(): void
    {
        $first = $this->persistPost('first');
        $second = $this->persistPost('second');
        $this->entityManager->flush();

        $connection = $this->entityManager->getConnection();
        $this->entityManager->createQuery('UPDATE '.Post::class." p SET p.title = 'dql'")->execute();
        foreach ([$first, $second] as $post) {
            $connection->executeStatement("UPDATE post SET title = 'raw' WHERE id = ?", [$post->getId()]);
        }

        $connection->beginTransaction();
        $connection->executeStatement('DELETE FROM post WHERE id = ?', [$first->getId()]);
        $connection->commit();

        $collector = $this->collector();
        $audited = $collector->getAuditedDirectWrites();

        $this->assertSame([], $collector->getDirectWrites());
        $this->assertFalse($collector->isSuspicious());
        $this->assertSame([Post::class, Post::class, Post::class], array_column($audited, 'class'));
        $this->assertSame([1, 2, 1], array_column($audited, 'count'));
        $this->assertSame([1, 2, 1], array_column($audited, 'audited'));
        $this->assertSame([2, 2, 1], array_column($audited, 'changes'), 'The rows changed by each statement, over its runs.');
        $this->assertSame([null, null, null], array_column($audited, 'reason'));

        $direct = array_values(array_filter($collector->getAudited(), static fn (array $row): bool => $row['direct']));
        $this->assertSame(['update', 'update', 'update', 'update', 'remove'], array_column($direct, 'type'));
        $this->assertCount(2, array_filter($collector->getAudited(), static fn (array $row): bool => !$row['direct']), 'The inserts of the flush.');
    }

    /**
     * The provider runs it in a transaction of its own, before the flush begins its own.
     */
    public function testADirectQueryRunByAnOnFlushListener(): void
    {
        $post = $this->persistPost('first');
        $this->entityManager->flush();

        $connection = $this->entityManager->getConnection();
        $listener = new readonly class($connection, (int) $post->getId()) {
            public function __construct(private Connection $connection, private int $id) {}

            public function onFlush(): void
            {
                $this->connection->executeStatement("UPDATE post SET title = 'listener' WHERE id = ?", [$this->id]);
            }
        };
        $this->entityManager->getEventManager()->addEventListener(Events::onFlush, $listener);
        $this->persistPost('second');
        $this->entityManager->flush();

        $collector = $this->collector();

        $this->assertSame([], $collector->getDirectWrites(), 'The INSERT of the flush is not a direct query.');
        $this->assertSame([], $collector->getNotAudited());
        $this->assertFalse($collector->isSuspicious());
        $this->assertSame([1], array_column($collector->getAuditedDirectWrites(), 'audited'));
    }

    /**
     * Past the limit of the records, the runs of a statement listed are still counted on its line.
     */
    public function testTheRunsOfAStatementListedPastTheLimit(): void
    {
        $post = $this->persistPost();
        $this->entityManager->flush();

        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        $connection->executeStatement('UPDATE post SET title = ? WHERE id = ?', ['listed', $post->getId()]);
        $connection->commit();
        // the INSERT of its entry, into a table that is not audited, is a line too
        for ($i = 2; $i < ChangeRecorder::MAX_RECORDS; ++$i) {
            $connection->executeStatement('UPDATE tag SET title = ? WHERE id = '.$i, ['tag']);
        }

        $connection->beginTransaction();
        $connection->executeStatement('UPDATE post SET title = ? WHERE id = ?', ['again', $post->getId()]);
        $connection->commit();
        $connection->executeStatement('UPDATE tag SET title = ? WHERE id = 0', ['not listed']);

        $collector = $this->collector();
        $listed = array_values(array_filter($collector->getAuditedDirectWrites(), static fn (array $write): bool => Post::class === $write['class']));
        $this->assertSame([2, 2], [$listed[0]['count'], $listed[0]['audited']]);
        $this->assertCount(ChangeRecorder::MAX_RECORDS - 1, $collector->getAuditedDirectWrites());
        $this->assertTrue($collector->isTruncated());
    }

    /**
     * The provider runs each of them in a transaction of its own: they are counted together, past the limit of the
     * records.
     */
    public function testTheRunsOfAStatementOutsideOfATransaction(): void
    {
        $post = $this->persistPost();
        $this->entityManager->flush();

        $connection = $this->entityManager->getConnection();
        for ($i = 0; $i <= ChangeRecorder::MAX_RECORDS; ++$i) {
            $connection->executeStatement('UPDATE post SET title = ? WHERE id = ?', ['title '.$i, $post->getId()]);
        }

        $collector = $this->collector();
        $audited = $collector->getAuditedDirectWrites();
        $this->assertCount(1, $audited);
        $this->assertSame([ChangeRecorder::MAX_RECORDS + 1, ChangeRecorder::MAX_RECORDS + 1], [$audited[0]['count'], $audited[0]['changes']]);
    }

    /**
     * The mode of the entity, not the one of the provider.
     */
    public function testADirectQueryOnAnEntityThatIgnoresThem(): void
    {
        $post = $this->persistPost();
        $this->entityManager->flush();
        $configuration = $this->provider()->getConfiguration();
        $entities = $configuration->getEntities();
        $entities[Post::class]['direct_queries'] = Configuration::DIRECT_QUERIES_IGNORE;
        $configuration->setEntities($entities);

        $this->entityManager->getConnection()->executeStatement("UPDATE post SET title = 'raw' WHERE id = ?", [$post->getId()]);

        $writes = $this->collector()->getDirectWrites();

        $this->assertCount(1, $writes);
        $this->assertSame('"direct_queries" is "ignore": only the changes made by a flush are audited', $writes[0]['reason']);
    }

    public function testAnInsertIsAudited(): void
    {
        $this->entityManager->getConnection()->executeStatement("INSERT INTO tag (title) VALUES ('raw')");

        $collector = $this->collector();
        $audited = $collector->getAuditedDirectWrites();

        $this->assertSame([], $collector->getDirectWrites());
        $this->assertCount(1, $audited);
        $this->assertSame([Tag::class, 1, 1, 1], [$audited[0]['class'], $audited[0]['count'], $audited[0]['audited'], $audited[0]['changes']]);
        $direct = array_values(array_filter($collector->getAudited(), static fn (array $row): bool => $row['direct']));
        $this->assertSame(['insert'], array_column($direct, 'type'));
    }

    public function testARefusedStatementIsNotListed(): void
    {
        $this->persistPost();
        $this->entityManager->flush();

        try {
            $this->entityManager->getConnection()->executeStatement('UPDATE post SET id = 100');
            $this->fail('The statement is refused.');
        } catch (UnauditableQueryException) {
        }

        $collector = $this->collector();
        $this->assertSame([], $collector->getDirectWrites(), 'It did not run.');
        $this->assertSame([], $collector->getAuditedDirectWrites());
    }

    public function testPanel(): void
    {
        $post = $this->persistPost();
        $this->entityManager->flush();
        $this->entityManager->getConnection()->executeStatement("UPDATE post SET title = 'x' WHERE id = ?", [$post->getId()]);

        $crawler = $this->profile('panel=dh_auditor');

        $this->assertSame(['2', '0', '0', '1'], $crawler->filter('.metric .value')->each(static fn ($node): string => $node->text()));
        $this->assertCount(0, $crawler->filter('#collector-content .status-warning'));
        $this->assertCount(0, $crawler->filter('#menu-profiler .selected .count'));
        $tables = $crawler->filter('#collector-content table');
        $this->assertCount(2, $tables);
        $this->assertStringContainsString("UPDATE post SET title = 'x' WHERE id = ?", $tables->eq(0)->text());
        $this->assertSame('1', $tables->eq(0)->filter('tbody td')->eq(4)->text(), 'Rows changed.');
        $this->assertStringContainsString('update (direct query)', $tables->eq(1)->text());
    }

    public function testToolbar(): void
    {
        $post = $this->persistPost();
        $this->entityManager->flush();
        $this->entityManager->getConnection()->executeStatement("UPDATE post SET title = 'x' WHERE id = ?", [$post->getId()]);

        $block = $this->toolbar()->filter('.sf-toolbar-block-dh_auditor');
        $this->assertCount(1, $block);
        $this->assertStringNotContainsString('sf-toolbar-status-yellow', (string) $block->attr('class'));
        $this->assertStringContainsString('Direct queries audited', $block->text());
    }
}
