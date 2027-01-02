<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Profiler;

use DH\Auditor\Auditor;
use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectQueryEvent;
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectQueryOutcome;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Comment;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use DH\AuditorBundle\Profiler\AuditorDataCollector;
use DH\AuditorBundle\Profiler\ChangeRecorder;
use DH\AuditorBundle\Tests\Fixtures\Profiler\Main\Draft;
use DH\AuditorBundle\Tests\Fixtures\Profiler\Main\Stock;
use DH\AuditorBundle\Tests\Fixtures\Profiler\Other\Invoice;
use DH\AuditorBundle\Tests\Fixtures\Profiler\Other\Parcel;
use DH\AuditorBundle\Tests\Fixtures\Profiler\Other\Refund;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Small]
final class AuditorDataCollectorTest extends ProfilerTestCase
{
    public function testNothingChanged(): void
    {
        $this->entityManager->flush();
        $collector = $this->collector();

        $this->assertTrue($collector->isEmpty());
        $this->assertFalse($collector->isSuspicious());
        $this->assertFalse($collector->isTruncated());
        $this->assertSame(0, $collector->getEntryCount());
    }

    public function testAuditedChanges(): void
    {
        $post = $this->persistPost();
        $this->entityManager->flush();
        $post->setTitle('Another title')->setBody('Another body');
        $this->entityManager->flush();

        $id = (string) $post->getId();
        $this->entityManager->remove($post);
        $this->entityManager->flush();

        $collector = $this->collector();
        $rows = $collector->getAudited();
        $ignored = 'the field has an #[Ignore] attribute or is listed in the "ignored_columns" of the entity';

        $this->assertSame([], $collector->getNotAudited());
        $this->assertFalse($collector->isSuspicious());
        $this->assertSame(3, $collector->getEntryCount());
        $this->assertSame(['insert', 'update', 'remove'], array_column($rows, 'type'));
        $this->assertSame([$id, $id, $id], array_column($rows, 'id'));
        $this->assertSame([Post::class, Post::class, Post::class], array_column($rows, 'class'));
        $this->assertSame(['title' => null, 'body' => $ignored, 'created_at' => null], $rows[0]['fields'], 'The null values of an inserted entity are left out.');
        $this->assertSame(['title' => null, 'body' => $ignored], $rows[1]['fields']);
        $this->assertSame([], $rows[2]['fields']);
    }

    public function testAssociations(): void
    {
        $post = $this->persistPost();
        $techno = new Tag()->setTitle('techno');
        $house = new Tag()->setTitle('house');
        $this->entityManager->persist($techno);
        $this->entityManager->persist($house);
        $this->entityManager->flush();
        $this->recorder()->reset();

        $post->addTag($techno)->addTag($house);
        $this->entityManager->flush();
        $post->removeTag($house);
        $this->entityManager->flush();
        $post->getTags()->clear();
        $this->entityManager->flush();

        $collector = $this->collector();
        // the tags have entries of their own, for the inverse side
        $rows = array_values(array_filter($collector->getAudited(), static fn (array $row): bool => Post::class === $row['class']));

        $this->assertSame([], $collector->getNotAudited());
        $this->assertSame(['associate', 'dissociate', 'dissociate'], array_column($rows, 'type'));
        $this->assertSame([2, 1, 1], array_column($rows, 'entries'));
        $this->assertSame([['tags' => null], ['tags' => null], ['tags' => null]], array_column($rows, 'fields'));
        $this->assertSame(['house'], $rows[1]['targets']);
        $this->assertEqualsCanonicalizing(['techno', 'house'], $rows[0]['targets']);
    }

    public function testReplacedEmptyCollection(): void
    {
        $post = $this->persistPost();
        $this->entityManager->flush();
        $this->entityManager->clear();
        $post = $this->entityManager->find(Post::class, $post->getId());
        $this->assertInstanceOf(Post::class, $post);
        $this->recorder()->reset();

        new \ReflectionProperty(Post::class, 'tags')->setValue($post, new ArrayCollection());
        $this->entityManager->flush();

        $collector = $this->collector();
        $this->assertSame(['no_difference'], array_column($collector->getNotAudited(), 'outcome'));
        $this->assertFalse($collector->isSuspicious());
    }

    public function testReplacedCollection(): void
    {
        $draft = new Draft('A draft');
        $draft->tags->add(new Tag()->setTitle('techno'));
        $this->entityManager->persist($draft->tags[0] ?? throw new \LogicException());
        $this->entityManager->persist($draft);
        $this->entityManager->flush();
        $this->recorder()->reset();

        $draft->tags = new ArrayCollection();
        $this->entityManager->flush();

        $this->assertSame(['dissociate'], array_column($this->collector()->getNotAudited(), 'type'));
    }

    /**
     * The entries are written together at the end: each change takes its own.
     */
    public function testAssociationChangedTwiceInATransaction(): void
    {
        $post = $this->persistPost();
        $tags = [];
        foreach (['techno', 'house', 'jungle'] as $title) {
            $this->entityManager->persist($tags[] = new Tag()->setTitle($title));
        }

        $this->entityManager->flush();
        $this->recorder()->reset();

        $this->entityManager->beginTransaction();
        $post->addTag($tags[0])->addTag($tags[1]);
        $this->entityManager->flush();
        $post->addTag($tags[2]);
        $this->entityManager->flush();
        $post->removeTag($tags[0]);
        $this->entityManager->flush();
        $post->getTags()->clear();
        $this->entityManager->flush();
        $this->entityManager->commit();

        $collector = $this->collector();
        $rows = array_values(array_filter($collector->getAudited(), static fn (array $row): bool => Post::class === $row['class']));

        $this->assertSame([], $collector->getNotAudited());
        $this->assertSame([['associate', 2], ['associate', 1], ['dissociate', 1], ['dissociate', 2]], \array_map(static fn (array $row): array => [$row['type'], $row['entries']], $rows));
    }

    /**
     * The collection of a removed entity goes with it, and its rows in the join table are audited apart.
     */
    public function testRemovedOwnerOfAnAssociation(): void
    {
        $post = $this->persistPost();
        $tag = new Tag()->setTitle('techno');
        $this->entityManager->persist($tag);
        $post->addTag($tag);
        $draft = new Draft('A draft');
        $draft->tags->add($tag);
        $this->entityManager->persist($draft);
        $this->entityManager->flush();
        $this->recorder()->reset();

        $this->entityManager->remove($draft);
        $this->entityManager->flush();

        $this->assertSame(['remove'], array_column($this->collector()->getNotAudited(), 'type'));
    }

    public function testInverseSideOfAnAssociation(): void
    {
        $post = $this->persistPost();
        $author = new Author()->setFullname('John Doe')->setEmail('john.doe@gmail.com');
        $this->entityManager->persist($author);
        $this->entityManager->flush();
        $this->recorder()->reset();

        $post->setAuthor($author);
        $this->entityManager->flush();

        $collector = $this->collector();
        $rows = array_column($collector->getAudited(), null, 'type');

        $this->assertSame([], $collector->getNotAudited());
        $this->assertCount(2, $rows);
        $this->assertSame(['author' => null], $rows['update']['fields']);
        $this->assertSame(Author::class, $rows['associate']['class'], 'An entry written without a change of its own is shown too.');
        $this->assertSame((string) $author->getId(), $rows['associate']['id']);
        $this->assertSame(['posts' => null], $rows['associate']['fields']);
        $this->assertSame(['A post'], $rows['associate']['targets']);
    }

    public function testEntitiesNotAudited(): void
    {
        $tag = new Tag()->setTitle('techno');
        $draft = new Draft('A draft');
        $draft->tags->add($tag);
        $comment = new Comment()->setBody('A comment')->setAuthor('Yoshi')->setCreatedAt(new \DateTimeImmutable('2026-01-01'));
        foreach ([$tag, $draft, $comment] as $entity) {
            $this->entityManager->persist($entity);
        }

        $this->entityManager->flush();

        $collector = $this->collector();
        $rows = $collector->getNotAudited();
        $notAuditable = 'the entity has no #[Auditable] attribute and is not listed in the "entities" option';

        $this->assertFalse($collector->isSuspicious(), 'An entity left out of the configuration is not a problem.');
        $this->assertSame(1, $collector->getEntryCount());
        $this->assertSame([
            [Draft::class, 'insert', (string) $draft->id, $notAuditable],
            [Comment::class, 'insert', (string) $comment->getId(), 'auditing is disabled for the entity (#[Auditable(enabled: false)], its "enabled" option or disableAuditFor())'],
            [Draft::class, 'associate', (string) $draft->id, $notAuditable],
        ], \array_map(static fn (array $row): array => [$row['class'], $row['type'], $row['id'], $row['reason']], $rows));
        $this->assertSame(['not_audited', 'not_audited', 'not_audited'], array_column($rows, 'outcome'));
    }

    public function testEntityManagerNotAudited(): void
    {
        $this->otherEntityManager->persist(new Parcel('P1'));
        $this->otherEntityManager->persist(new Invoice('I1'));
        $this->otherEntityManager->flush();

        $collector = $this->collector();
        $rows = $collector->getNotAudited();

        $this->assertTrue($collector->isSuspicious());
        $this->assertSame([Invoice::class, Parcel::class], array_column($rows, 'class'), 'The changes to look at come first.');
        $this->assertSame(['entity_manager_not_audited', 'not_audited'], array_column($rows, 'outcome'));
        $this->assertSame([true, false], array_column($rows, 'suspicious'));
        $this->assertSame('the auditor does not listen to its entity manager: is it one of the "auditing_services"?', $rows[0]['reason']);
        $this->assertSame('1', $rows[0]['id']);
        $this->assertSame([['reference' => null], ['reference' => null]], array_column($rows, 'fields'), 'One reason is enough.');
    }

    public function testDisabledEntityOfAnotherEntityManager(): void
    {
        $this->otherEntityManager->persist(new Refund('R1'));
        $this->otherEntityManager->flush();

        $collector = $this->collector();

        $this->assertFalse($collector->isSuspicious(), 'It is a choice of the application.');
        $this->assertStringStartsWith('auditing is disabled for the entity', $collector->getNotAudited()[0]['reason']);
    }

    /**
     * The entity managers of a connection share its listeners: the auditor listens to both.
     */
    public function testEntityManagerSharingTheConnectionOfAnAuditedOne(): void
    {
        $entityManager = new EntityManager($this->entityManager->getConnection(), $this->otherEntityManager->getConfiguration(), $this->entityManager->getEventManager());
        $metadata = [$entityManager->getClassMetadata(Invoice::class), $entityManager->getClassMetadata(Parcel::class)];
        new SchemaTool($entityManager)->createSchema($metadata);

        $entityManager->persist(new Invoice('I1'));
        $entityManager->persist(new Parcel('P1'));
        $entityManager->flush();

        $this->assertSame(['entity_manager_not_audited', 'not_audited'], array_column($this->collector()->getNotAudited(), 'outcome'));
    }

    /**
     * The resolver is called earlier than without the panel.
     */
    public function testFailureOfTheResolver(): void
    {
        $configuration = $this->provider()->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);
        $configuration->setIgnoredColumnsResolver(static fn (Post $post): array => null === $post->getId() ? throw new \LogicException('No identifier yet.') : []);

        $post = $this->persistPost();
        $this->entityManager->flush();

        $collector = $this->collector();
        $this->assertNotNull($post->getId(), 'The flush does not fail.');
        $this->assertSame('No identifier yet.', $collector->getFailure());
        $this->assertTrue($collector->isSuspicious());
        $this->assertSame(1, $collector->getEntryCount(), 'The entries are still there.');
        $this->assertSame([], $collector->getDirectWrites(), 'The statements of the flush are not direct queries.');

        $this->recorder()->reset();
        $this->assertNull($this->collector()->getFailure());
    }

    public function testInvalidConfiguration(): void
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getConnectionNames')->willThrowException(new \LogicException('Invalid.'));
        $recorder = new ChangeRecorder($this->provider(...), static fn (): ManagerRegistry => $registry);
        $recorder->recordStatement('default', 'DELETE FROM post');

        $collector = new AuditorDataCollector($recorder, $this->provider(...), static fn (): ManagerRegistry => $registry);
        $collector->lateCollect();

        $this->assertSame('Invalid.', $collector->getFailure());
        $this->assertFalse($collector->isEmpty());
    }

    /**
     * The changes of a flush that fails before its transaction begins are not the ones of the next one.
     */
    public function testFlushThatNeverBegins(): void
    {
        $listener = new class {
            public bool $isFailing = true;

            public function onFlush(): void
            {
                $this->isFailing = !$this->isFailing;
                if (!$this->isFailing) {
                    throw new \LogicException('Refused.');
                }
            }
        };
        $dispatcher = $this->entityManager->getEventManager();
        $dispatcher->addEventListener([Events::onFlush], $listener);

        $post = $this->persistPost('Refused');

        try {
            $this->entityManager->flush();
            $this->fail('The listener refuses the flush.');
        } catch (\LogicException) {
        }

        // not in the flush
        $this->entityManager->getConnection()->executeStatement("UPDATE post SET title = 'x'");
        $this->entityManager->detach($post);
        $post = $this->persistPost();
        $this->entityManager->flush();

        $collector = $this->collector();
        $this->assertSame(['rolled_back'], array_column($collector->getNotAudited(), 'outcome'));
        $this->assertContains((string) $post->getId(), array_column($collector->getAudited(), 'id'));
        $this->assertCount(1, $collector->getDirectWrites());
    }

    /**
     * The listeners alone audit nothing: the entries are written by the middleware, when the transaction is committed.
     */
    public function testMissingMiddleware(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getConnectionNames')->willReturn(['bare' => 'doctrine.dbal.bare_connection']);
        $registry->method('getConnection')->willReturn($connection);
        $recorder = new ChangeRecorder($this->provider(...), static fn (): ManagerRegistry => $registry);

        $eventManager = new EventManager();
        $entityManager = new EntityManager($connection, $this->entityManager->getConfiguration(), $eventManager);
        new SchemaTool($entityManager)->createSchema([$entityManager->getClassMetadata(Tag::class)]);
        $eventManager->addEventListener([Events::onFlush], $this->provider()->getDoctrineSubscriber());
        $eventManager->addEventListener([Events::onFlush, Events::postFlush], $recorder);

        $entityManager->persist(new Tag()->setTitle('techno'));
        $entityManager->flush();

        $rows = $recorder->getRows();
        $this->assertCount(1, $rows);
        $this->assertSame(['missing_middleware', true], [$rows[0]['outcome'], $rows[0]['suspicious']]);
    }

    public function testOnlyIgnoredFields(): void
    {
        $post = $this->persistPost();
        $this->entityManager->flush();
        $this->recorder()->reset();

        $post->setBody('Another body');
        $this->entityManager->flush();

        $collector = $this->collector();

        $this->assertSame(0, $collector->getEntryCount());
        $this->assertFalse($collector->isSuspicious());
        $this->assertSame(['only_ignored_fields'], array_column($collector->getNotAudited(), 'outcome'));
        $this->assertSame(['body'], array_keys($collector->getNotAudited()[0]['fields']));
    }

    public function testNoDifference(): void
    {
        $stock = new Stock(12);
        $this->entityManager->persist($stock);
        $this->entityManager->flush();
        $this->recorder()->reset();

        $stock->quantity = '12';
        $this->entityManager->flush();

        $this->assertSame(['no_difference'], array_column($this->collector()->getNotAudited(), 'outcome'));
    }

    #[TestWith([-1])]
    #[TestWith([2_000_000])]
    public function testStoppedByAListener(int $priority): void
    {
        $dispatcher = self::getContainer()->get('event_dispatcher');
        $this->assertInstanceOf(\Symfony\Component\EventDispatcher\EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(LifecycleEvent::class, static fn (LifecycleEvent $event) => $event->stopPropagation(), $priority);

        $this->persistPost();
        $this->entityManager->flush();

        $collector = $this->collector();

        $this->assertSame(0, $collector->getEntryCount());
        $this->assertFalse($collector->isSuspicious(), 'It is a choice of the application.');
        $this->assertSame(['stopped_by_listener'], array_column($collector->getNotAudited(), 'outcome'));
    }

    public function testAuditingDisabled(): void
    {
        $this->provider()->getAuditor()->getConfiguration()->disable();
        $this->persistPost();
        $this->entityManager->flush();

        $this->assertSame(['auditing is disabled by the "enabled" option of the auditor configuration'], array_column($this->collector()->getNotAudited(), 'reason'));
    }

    public function testRolledBackTransaction(): void
    {
        $this->entityManager->beginTransaction();
        $this->persistPost();
        $this->entityManager->flush();

        $this->assertSame(['not_committed'], array_column($this->collector()->getNotAudited(), 'outcome'));

        $this->entityManager->getConnection()->executeStatement("UPDATE post SET title = 'x'");
        $this->entityManager->rollback();

        $collector = $this->collector();
        $this->assertSame(['rolled_back'], array_column($collector->getNotAudited(), 'outcome'));
        $this->assertSame([], $collector->getAudited());
        $this->assertSame([], $collector->getDirectWrites(), 'A direct query rolled back changed nothing.');
        $this->assertFalse($collector->isSuspicious());
    }

    public function testRolledBackNestedTransaction(): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        $this->persistPost('Kept');
        $this->entityManager->flush();

        $connection->beginTransaction();
        $post = $this->persistPost('Rolled back');
        $this->entityManager->flush();
        $connection->executeStatement("UPDATE post SET title = 'x'");
        $connection->rollBack();
        $this->entityManager->detach($post);

        $this->persistPost('Kept too');
        $this->entityManager->flush();
        $connection->commit();

        $collector = $this->collector();

        $this->assertSame(['rolled_back'], array_column($collector->getNotAudited(), 'outcome'));
        $this->assertSame((string) $post->getId(), $collector->getNotAudited()[0]['id']);
        $this->assertSame(['audited', 'audited'], array_column($collector->getAudited(), 'outcome'));
        $this->assertSame([], $collector->getDirectWrites());
    }

    public function testFailedFlushInsideATransaction(): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        $this->persistPost();
        $this->entityManager->flush();
        $this->entityManager->persist(new Post()->setTitle('Without body'));

        try {
            $this->entityManager->flush();
            $this->fail('The body of a post is required.');
        } catch (Exception) {
        }

        // the flush is over: this one is a direct query
        $connection->executeStatement("UPDATE post SET title = 'x'");
        $connection->commit();

        $collector = $this->collector();

        $this->assertSame(['rolled_back'], array_column($collector->getNotAudited(), 'outcome'));
        $this->assertSame(1, $collector->getEntryCount());
        $this->assertCount(1, $collector->getDirectWrites());
    }

    /**
     * Both updates are written at the end: each one has its entry.
     */
    public function testEntityUpdatedTwiceInATransaction(): void
    {
        $post = $this->persistPost();
        $this->entityManager->flush();
        $this->recorder()->reset();

        $this->entityManager->beginTransaction();
        $post->setTitle('Second title');
        $this->entityManager->flush();
        $post->setTitle('Third title');
        $this->entityManager->flush();
        $this->entityManager->commit();

        $collector = $this->collector();

        $this->assertSame([], $collector->getNotAudited());
        $this->assertSame([1, 1], array_column($collector->getAudited(), 'entries'));
    }

    public function testDirectWrites(): void
    {
        $this->persistPost();
        $this->entityManager->flush();
        $this->recorder()->reset();

        $connection = $this->entityManager->getConnection();
        $this->entityManager->createQuery('UPDATE '.Post::class." p SET p.title = 'dql'")->execute();
        foreach (['one', 'two'] as $title) {
            $connection->executeStatement('UPDATE post SET title = ?', [$title]);
        }

        $connection->beginTransaction();
        $connection->executeStatement('DELETE FROM "post"');
        // neither the entity nor the entity manager is audited
        $connection->executeStatement("UPDATE draft SET title = 'x'");
        $this->otherEntityManager->getConnection()->executeStatement("UPDATE invoice SET reference = 'x'");
        $connection->executeQuery('SELECT * FROM post');
        $connection->commit();

        $collector = $this->collector();
        $writes = $collector->getDirectWrites();

        $this->assertTrue($collector->isSuspicious());
        $this->assertFalse($collector->isEmpty());
        $this->assertSame([Post::class, Post::class, Post::class], array_column($writes, 'class'));
        $this->assertSame(['default', 'default', 'default'], array_column($writes, 'connection'));
        $this->assertSame([1, 2, 1], array_column($writes, 'count'));
        $this->assertStringStartsWith('UPDATE post SET title =', $writes[0]['sql']);
        $this->assertSame('DELETE FROM "post"', $writes[2]['sql']);
        $this->assertSame([0, 0, 0], array_column($writes, 'audited'));
        $this->assertSame('"direct_queries" is "ignore": only the changes made by a flush are audited', $writes[0]['reason']);
        $this->assertSame([], $collector->getAuditedDirectWrites());
    }

    /**
     * The provider tells what became of each direct query it saw (DirectQueryEvent), before the middleware sees it run.
     */
    public function testWhatTheProviderToldOfTheDirectQueries(): void
    {
        $connection = $this->entityManager->getConnection();
        $run = function (string $sql, ?DirectQueryOutcome $outcome, ?string $reason = null, int $changes = 0) use ($connection): void {
            if ($outcome instanceof DirectQueryOutcome) {
                $this->dispatcher()->dispatch(new DirectQueryEvent($connection, $sql, 'post', [Post::class], $outcome, $reason, $changes));
            }

            $connection->executeStatement($sql);
        };

        $run("UPDATE post SET title = 'reported'", DirectQueryOutcome::Reported);
        $run("UPDATE post SET title = 'unsupported'", DirectQueryOutcome::NotAudited, 'it is not supported');
        $run("UPDATE post SET title = 'once'", DirectQueryOutcome::Audited, null, 2);
        $run("UPDATE post SET title = 'once'", null);
        $run("UPDATE post SET title = 'audited'", DirectQueryOutcome::Audited, null, 3);
        // told for another connection
        $this->dispatcher()->dispatch(new DirectQueryEvent($this->otherEntityManager->getConnection(), "UPDATE post SET title = 'other'", 'post', [Post::class], DirectQueryOutcome::Audited));
        $run("UPDATE post SET title = 'other'", null);

        $collector = $this->collector();

        $this->assertSame([
            "UPDATE post SET title = 'reported'" => 'reported by a warning ("direct_queries" is "warn")',
            "UPDATE post SET title = 'unsupported'" => 'run without audit, it is not supported ("direct_queries_unsupported" is "log")',
            "UPDATE post SET title = 'once'" => '1 of 2 runs audited; "direct_queries" is "ignore": only the changes made by a flush are audited',
            "UPDATE post SET title = 'other'" => '"direct_queries" is "ignore": only the changes made by a flush are audited',
        ], array_column($collector->getDirectWrites(), 'reason', 'sql'));
        $audited = $collector->getAuditedDirectWrites();
        $this->assertCount(1, $audited);
        $this->assertSame(["UPDATE post SET title = 'audited'", 1, 1, 3], [$audited[0]['sql'], $audited[0]['count'], $audited[0]['audited'], $audited[0]['changes']]);
        $this->assertFalse($collector->isEmpty());

        $this->recorder()->reset();
        $this->dispatcher()->dispatch(new DirectQueryEvent($connection, "UPDATE post SET title = 'forgotten'", 'post', [Post::class], DirectQueryOutcome::Audited));
        $this->recorder()->reset();
        $connection->executeStatement("UPDATE post SET title = 'forgotten'");
        $this->assertSame([0], array_column($this->collector()->getDirectWrites(), 'audited'), 'What was told is forgotten at the reset.');
    }

    /**
     * The statements the middleware does not take for writes are told by the provider alone.
     */
    public function testADirectQueryToldByTheProviderAlone(): void
    {
        $connection = $this->entityManager->getConnection();
        $this->dispatcher()->dispatch(new DirectQueryEvent($connection, 'TRUNCATE post', 'post', [Post::class], DirectQueryOutcome::NotAudited, 'TRUNCATE is not audited'));
        $connection->beginTransaction();
        $this->dispatcher()->dispatch(new DirectQueryEvent($connection, "WITH c AS (SELECT 1) UPDATE post SET title = 'x'", 'post', [Post::class], DirectQueryOutcome::Reported));
        $this->dispatcher()->dispatch(new DirectQueryEvent($connection, "WITH c AS (SELECT 1) UPDATE post SET title = 'x'", 'post', [Post::class], DirectQueryOutcome::Reported));
        $connection->commit();

        $writes = $this->collector()->getDirectWrites();

        $this->assertSame(['TRUNCATE post', "WITH c AS (SELECT 1) UPDATE post SET title = 'x'"], array_column($writes, 'sql'));
        $this->assertSame([1, 2], array_column($writes, 'count'));
        $this->assertSame('run without audit, TRUNCATE is not audited ("direct_queries_unsupported" is "log")', $writes[0]['reason']);
        $this->assertSame('reported by a warning ("direct_queries" is "warn")', $writes[1]['reason']);
    }

    /**
     * A statement run by a listener during a flush is taken for a part of it, whatever the provider tells of it.
     */
    public function testADirectQueryToldDuringAFlush(): void
    {
        $connection = $this->entityManager->getConnection();
        $dispatcher = $this->dispatcher();
        $listener = new readonly class($dispatcher, $connection) {
            public function __construct(private EventDispatcherInterface $dispatcher, private Connection $connection) {}

            public function postPersist(): void
            {
                $this->dispatcher->dispatch(new DirectQueryEvent($this->connection, 'TRUNCATE tag', 'tag', [Tag::class], DirectQueryOutcome::NotAudited, 'TRUNCATE is not audited'));
            }
        };
        $this->entityManager->getEventManager()->addEventListener(Events::postPersist, $listener);
        $this->persistPost();
        $this->entityManager->flush();
        $this->entityManager->getEventManager()->removeEventListener(Events::postPersist, $listener);

        $this->assertSame([], $this->collector()->getDirectWrites());
    }

    /**
     * What the provider told is matched with the next write of the connection only.
     */
    public function testWhatIsToldIsForgottenAtTheNextWrite(): void
    {
        $connection = $this->entityManager->getConnection();
        $this->dispatcher()->dispatch(new DirectQueryEvent($connection, "UPDATE post SET title = 'rewritten'", 'post', [Post::class], DirectQueryOutcome::Audited));
        $connection->executeQuery('SELECT 1');
        $connection->executeStatement("UPDATE post SET title = 'another'");
        $connection->executeStatement("UPDATE post SET title = 'rewritten'");

        $this->assertSame([0, 0], array_column($this->collector()->getDirectWrites(), 'audited'));
    }

    public function testAnAuditedDirectQueryIsNotEmpty(): void
    {
        $connection = $this->entityManager->getConnection();
        $this->dispatcher()->dispatch(new DirectQueryEvent($connection, "UPDATE post SET title = 'x'", 'post', [Post::class], DirectQueryOutcome::Audited));
        $connection->executeStatement("UPDATE post SET title = 'x'");

        $collector = $this->collector();
        $this->assertSame([], $collector->getDirectWrites());
        $this->assertFalse($collector->isSuspicious());
        $this->assertFalse($collector->isEmpty());
    }

    public function testDirectWriteNotCommittedYet(): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        $connection->executeStatement("UPDATE post SET title = 'x'");

        $this->assertCount(1, $this->collector()->getDirectWrites());

        $connection->rollBack();
        $this->assertSame([], $this->collector()->getDirectWrites());
    }

    /**
     * The audit entries are written the usual way, and once.
     */
    public function testAuditLogIsTheSame(): void
    {
        $post = $this->persistPost();
        $this->entityManager->flush();
        $reader = self::getContainer()->get(Reader::class);
        $this->assertInstanceOf(Reader::class, $reader);

        $entries = $reader->createQuery(Post::class, ['object_id' => $post->getId()])->execute();

        $this->assertCount(1, $entries);
    }

    /**
     * An entry dispatched by the application, outside of a transaction: its listeners have not run when it is seen.
     */
    public function testEntryDispatchedByHand(): void
    {
        $auditor = self::getContainer()->get(Auditor::class);
        $this->assertInstanceOf(Auditor::class, $auditor);
        $payload = [
            'entity' => Tag::class,
            'table' => 'tag_audit',
            'type' => 'update',
            'object_id' => '12',
            'discriminator' => null,
            'transaction_id' => '01JGABCDEFGHJKMNPQRSTVWXYZ',
            'diffs' => json_encode(['source' => ['id' => 12], 'changes' => ['title' => ['old' => 'a', 'new' => 'b']]], JSON_THROW_ON_ERROR),
            'blame_id' => null,
            'created_at' => '2026-01-01 00:00:00.000000',
        ];

        $dispatcher = $auditor->getEventDispatcher();
        $this->assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->dispatch(new LifecycleEvent($payload));

        $rows = $this->collector()->getAudited();
        $this->assertCount(1, $rows);
        $this->assertSame([Tag::class, '12', 'update', ['title' => null]], [$rows[0]['class'], $rows[0]['id'], $rows[0]['type'], $rows[0]['fields']]);
    }

    public function testTooManyChanges(): void
    {
        for ($i = 0; $i <= ChangeRecorder::MAX_RECORDS; ++$i) {
            $this->entityManager->persist(new Tag()->setTitle('tag '.$i));
        }

        $this->entityManager->flush();

        $collector = $this->collector();
        $this->assertTrue($collector->isTruncated());
        $this->assertCount(ChangeRecorder::MAX_RECORDS, $collector->getAudited());
        $this->assertSame([], $collector->getNotAudited());

        $this->recorder()->reset();
        $this->assertFalse($this->collector()->isTruncated());
        $this->assertTrue($this->collector()->isEmpty());
    }

    /**
     * They are told apart from the others when the profile is saved.
     */
    public function testTooManyDirectWritesOnOtherTables(): void
    {
        $recorder = $this->recorder();
        for ($i = 0; $i <= ChangeRecorder::MAX_RECORDS; ++$i) {
            $recorder->recordStatement('default', 'DELETE FROM draft WHERE id = '.$i);
        }

        $collector = $this->collector();
        $this->assertSame([], $collector->getDirectWrites());
        $this->assertTrue($collector->isTruncated());
        $this->assertFalse($collector->isEmpty(), 'Something may be missing.');

        $this->persistPost();
        $this->entityManager->flush();
        $this->assertSame(1, $this->collector()->getEntryCount());
    }

    private function dispatcher(): EventDispatcherInterface
    {
        $auditor = self::getContainer()->get(Auditor::class);
        $this->assertInstanceOf(Auditor::class, $auditor);
        $dispatcher = $auditor->getEventDispatcher();
        $this->assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        return $dispatcher;
    }

    private function recorder(): ChangeRecorder
    {
        $recorder = self::getContainer()->get(ChangeRecorder::class);
        $this->assertInstanceOf(ChangeRecorder::class, $recorder);

        return $recorder;
    }
}
