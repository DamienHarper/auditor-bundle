<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Retention;

use DH\Auditor\Event\CheckpointCreatedEvent;
use DH\Auditor\Exception\CheckpointDispatchException;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\SchemaSetupTrait;
use DH\AuditorBundle\Retention\PruneAuditLogsHandler;
use DH\AuditorBundle\Retention\PruneAuditLogsMessage;
use DH\AuditorBundle\Tests\App\Logger\MemoryLogger;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * The scheduled pruning of a chained audit table whose prune checkpoint cannot be published.
 *
 * @internal
 */
#[Small]
final class PruneChainedAuditLogsHandlerTest extends TestCase
{
    use SchemaSetupTrait;

    public function testAPruneWhoseCheckpointIsNotPublishedIsLoggedAsPruned(): void
    {
        $this->connection()->executeStatement("UPDATE post_audit SET created_at = '2000-01-01 00:00:00' WHERE type = 'insert'");
        $failure = new \RuntimeException('Unreachable storage.');
        $this->provider->getAuditor()->getEventDispatcher()->addListener(CheckpointCreatedEvent::class, static function () use ($failure): never {
            throw $failure;
        });
        $logger = new MemoryLogger();

        try {
            new PruneAuditLogsHandler($this->provider, 'P1D', $logger, new LockFactory(new InMemoryStore()))(new PruneAuditLogsMessage());
            $this->fail('The failure of the publication must fail the run.');
        } catch (CheckpointDispatchException $checkpointDispatchException) {
            $this->assertSame($failure, $checkpointDispatchException->getPrevious());
        }

        $records = $logger->records('Audit logs of "{entity}" were pruned, but their prune checkpoint could not be published: {error}');
        $this->assertCount(1, $records);
        $this->assertSame(['error', Post::class, $checkpointDispatchException], [$records[0]['level'], $records[0]['context']['entity'], $records[0]['context']['exception']]);
        $this->assertSame($checkpointDispatchException->statements, $records[0]['context']['statements']);
        $this->assertStringStartsWith('DELETE FROM post_audit', $checkpointDispatchException->statements[0] ?? '');
        $this->assertSame([], $logger->records('Audit logs of "{entity}" could not be pruned: {error}'));
        $this->assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM post_audit'));
        $this->assertCount(1, new IntegrityManager($this->provider)->getCheckpoints('post_audit'), 'The prune checkpoint is stored.');
    }

    private function connection(): Connection
    {
        return $this->provider->getStorageServiceForEntity(Post::class)->getEntityManager()->getConnection();
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true],
            Post::class => ['enabled' => true, 'integrity' => true],
        ]);
    }

    private function setupEntities(): void
    {
        $em = $this->provider->getAuditingServiceForEntity(Author::class)->getEntityManager();

        $author = new Author()->setFullname('Alice')->setEmail('alice@example.com');
        $post = new Post()->setTitle('Hello')->setBody('Body')->setCreatedAt(new \DateTimeImmutable('2026-01-01'))->setAuthor($author);
        $em->persist($author);
        $em->persist($post);
        $em->flush();

        $post->setTitle('Hello world');
        $em->flush();
    }
}
