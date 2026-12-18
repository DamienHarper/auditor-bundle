<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Integrity;

use DH\Auditor\Event\ChainVerifiedEvent;
use DH\Auditor\Event\CheckpointCreatedEvent;
use DH\Auditor\Integrity\Anchor\NdjsonCheckpointLog;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\IntegrityReport;
use DH\Auditor\Integrity\KeyPair;
use DH\Auditor\Integrity\ViolationKind;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Provider\Doctrine\Persistence\Schema\SchemaManager;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\DefaultSchemaSetupTrait;
use DH\AuditorBundle\Integrity\VerifyAuditLogsHandler;
use DH\AuditorBundle\Integrity\VerifyAuditLogsMessage;
use DH\AuditorBundle\Tests\App\Logger\MemoryLogger;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 */
#[Small]
final class VerifyAuditLogsHandlerTest extends TestCase
{
    use DefaultSchemaSetupTrait;

    private static ?KeyPair $keyPair = null;

    public function testEveryChainedTableIsVerifiedAndReported(): void
    {
        $this->writeAuthorAndPost();
        $logger = new MemoryLogger();
        $dispatcher = new EventDispatcher();
        $reports = [];
        $dispatcher->addListener(ChainVerifiedEvent::class, static function (ChainVerifiedEvent $event) use (&$reports): void {
            $reports[] = $event->report;
        });

        new VerifyAuditLogsHandler($this->provider, $dispatcher, logger: $logger)(new VerifyAuditLogsMessage());

        $this->assertSame([$this->auditTable(Author::class), $this->auditTable(Post::class)], array_map(static fn (IntegrityReport $report): string => $report->auditTable, $reports));
        $this->assertTrue($reports[0]->isValid());
        $records = $logger->records('Audit table "{table}" verified: {entries} entries, no violation.');
        $this->assertCount(2, $records);
        $this->assertSame($reports[0]->entries, $records[0]['context']['entries']);

        // A modified entry: logged as an error, the event says it, the run does not fail.
        $connection = $this->provider->getStorageServiceForEntity(Post::class)->getEntityManager()->getConnection();
        $connection->executeStatement('UPDATE '.$this->auditTable(Post::class)." SET blame_id = '666'");
        $reports = [];

        new VerifyAuditLogsHandler($this->provider, $dispatcher, logger: $logger)(new VerifyAuditLogsMessage());

        $this->assertTrue($reports[0]->isValid());
        $this->assertFalse($reports[1]->isValid());
        $errors = $logger->records('Audit table "{table}" failed its verification: {violation_count} violation(s).');
        $this->assertCount(1, $errors);
        $this->assertSame($this->auditTable(Post::class), $errors[0]['context']['table']);
        $this->assertSame(ViolationKind::ModifiedEntry->value, $errors[0]['context']['violations'][0]['kind']);
    }

    public function testTheCheckpointsAreComparedWithTheAnchoredCopy(): void
    {
        $path = sys_get_temp_dir().'/dh_auditor_bundle_anchor_'.bin2hex(random_bytes(4)).'.ndjson';
        $log = new NdjsonCheckpointLog($path);
        $this->provider->getAuditor()->getEventDispatcher()->addListener(CheckpointCreatedEvent::class, static function (CheckpointCreatedEvent $event) use ($log): void {
            $log->publish($event->checkpoint);
        });

        try {
            $this->writeAuthorAndPost();
            $manager = new IntegrityManager($this->provider);
            $checkpoint = $manager->seal($this->auditTable(Post::class));
            $this->assertInstanceOf(Checkpoint::class, $checkpoint);
            $connection = $this->provider->getStorageServiceForEntity(Post::class)->getEntityManager()->getConnection();
            $connection->executeStatement('DELETE FROM '.$this->provider->getConfiguration()->getCheckpointTableName().' WHERE id = ?', [$checkpoint->id]);
            $logger = new MemoryLogger();

            new VerifyAuditLogsHandler($this->provider, new EventDispatcher(), anchor: $log, logger: $logger)(new VerifyAuditLogsMessage());

            $errors = $logger->records('Audit table "{table}" failed its verification: {violation_count} violation(s).');
            $this->assertCount(1, $errors);
            $this->assertSame(ViolationKind::AnchorMismatch->value, $errors[0]['context']['violations'][0]['kind']);

            unlink($path);
            $this->expectExceptionMessageIsOrContains('cannot be read');

            try {
                new VerifyAuditLogsHandler($this->provider, new EventDispatcher(), anchor: $log, logger: $logger)(new VerifyAuditLogsMessage());
            } finally {
                $this->assertCount(1, $logger->records('The anchored copy of the checkpoints could not be read: {error}'));
            }
        } finally {
            @unlink($path);
        }
    }

    public function testATableThatCannotBeVerifiedDoesNotStopTheOthers(): void
    {
        $this->writeAuthorAndPost();
        $connection = $this->provider->getStorageServiceForEntity(Author::class)->getEntityManager()->getConnection();
        $connection->executeStatement('DROP TABLE '.$this->auditTable(Author::class));
        $logger = new MemoryLogger();

        try {
            new VerifyAuditLogsHandler($this->provider, new EventDispatcher(), logger: $logger)(new VerifyAuditLogsMessage());
            $this->fail('The failure of a table should be thrown.');
        } catch (\Throwable) {
        }

        $this->assertCount(1, $logger->records('Audit table "{table}" could not be verified: {error}'));
        $this->assertCount(1, $logger->records('Audit table "{table}" verified: {entries} entries, no violation.'), 'The other tables are verified.');
    }

    private function createAndInitDoctrineProvider(): void
    {
        $this->provider = $this->createDoctrineProvider($this->createProviderConfiguration([
            'integrity' => true,
            'integrity_signing_key' => (self::$keyPair ??= KeyPair::generate())->secretKey,
        ]));
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true],
            Post::class => ['enabled' => true],
        ]);
    }

    private function writeAuthorAndPost(): void
    {
        $entityManager = $this->provider->getStorageServiceForEntity(Post::class)->getEntityManager();
        $author = new Author()->setFullname('John')->setEmail('john@example.com');
        $post = new Post()->setTitle('First')->setBody('Body')->setCreatedAt(new \DateTimeImmutable())->setAuthor($author);
        $entityManager->persist($author);
        $entityManager->persist($post);
        $entityManager->flush();
    }

    private function auditTable(string $entity): string
    {
        $table = new SchemaManager($this->provider)->resolveAuditTableName($entity, $this->provider->getConfiguration());
        \assert(\is_string($table));

        return $table;
    }
}
