<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Integrity;

use DH\Auditor\Event\CheckpointCreatedEvent;
use DH\Auditor\Exception\CheckpointDispatchException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Exception\TimestampException;
use DH\Auditor\Integrity\Anchor\NdjsonCheckpointLog;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointKind;
use DH\Auditor\Integrity\KeyPair;
use DH\Auditor\Integrity\SignatureStatus;
use DH\Auditor\Integrity\Timestamp\Timestamp;
use DH\Auditor\Integrity\Timestamp\TimestampAuthorityInterface;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Provider\Doctrine\Persistence\Schema\SchemaManager;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Integrity\FakeTimestampAuthority;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\DefaultSchemaSetupTrait;
use DH\AuditorBundle\Integrity\SealAuditLogsHandler;
use DH\AuditorBundle\Integrity\SealAuditLogsMessage;
use DH\AuditorBundle\Tests\App\Logger\MemoryLogger;
use Doctrine\DBAL\Exception as DBALException;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class SealAuditLogsHandlerTest extends TestCase
{
    use DefaultSchemaSetupTrait;

    private static ?KeyPair $keyPair = null;

    private ?string $signingKey = null;

    private bool $authorChained = false;

    /**
     * @var list<TimestampAuthorityInterface>
     */
    private array $authorities = [];

    public function testEveryChainedTableIsSealedOnce(): void
    {
        $this->writeAuthorAndPost();
        $logger = new MemoryLogger();
        $handler = new SealAuditLogsHandler($this->provider, $logger);

        $handler(new SealAuditLogsMessage());

        $manager = new IntegrityManager($this->provider);
        $this->assertSame([$this->auditTable(Post::class)], array_keys($manager->getChainedTables()), 'Only the chained tables are sealed.');
        $checkpoints = $manager->getCheckpoints($this->auditTable(Post::class));
        $this->assertCount(1, $checkpoints);
        $this->assertSame(CheckpointKind::Seal, $checkpoints[0]->kind);
        $this->assertSame(SignatureStatus::Valid, $this->provider->getConfiguration()->getCheckpointSigner()?->verify($checkpoints[0]));
        $this->assertCount(1, $logger->records('Audit table "{table}" sealed up to entry {entry}.'));
        $report = $manager->verify($this->auditTable(Post::class));
        $this->assertTrue($report->isValid());

        // Nothing written since: the second run leaves the table as it is.
        $handler(new SealAuditLogsMessage());

        $this->assertCount(1, $manager->getCheckpoints($this->auditTable(Post::class)));
        $this->assertCount(1, $logger->records('Audit table "{table}" already sealed.'));
    }

    public function testATableThatCannotBeSealedDoesNotStopTheOthers(): void
    {
        $this->authorChained = true;
        $this->rebuildProvider();
        $this->writeAuthorAndPost();
        $connection = $this->provider->getStorageServiceForEntity(Author::class)->getEntityManager()->getConnection();
        $connection->executeStatement('DROP TABLE '.$this->auditTable(Author::class));
        $logger = new MemoryLogger();

        $thrown = null;
        // a copy that does not exist: only the tables with checkpoints are reported
        $log = new NdjsonCheckpointLog(sys_get_temp_dir().'/dh_auditor_bundle_anchor_'.bin2hex(random_bytes(4)).'.ndjson');

        try {
            new SealAuditLogsHandler($this->provider, $logger, $log)(new SealAuditLogsMessage());
        } catch (\Throwable $throwable) {
            $thrown = $throwable;
        }

        $this->assertInstanceOf(DBALException::class, $thrown, 'The failure of a table is thrown.');
        $this->assertSame([], $logger->records('The checkpoints of audit table "{table}" could not be appended to the anchored copy: {error}'));
        $missing = $logger->records('The anchored copy of the checkpoints does not exist, although audit table "{table}" has checkpoints: create it empty to append them, unless it was deleted.');
        $this->assertCount(1, $missing);
        $this->assertSame($this->auditTable(Post::class), $missing[0]['context']['table']);

        $errors = $logger->records('Audit table "{table}" could not be sealed: {error}');
        $this->assertCount(1, $errors);
        $this->assertSame($this->auditTable(Author::class), $errors[0]['context']['table']);
        $this->assertCount(1, new IntegrityManager($this->provider)->getCheckpoints($this->auditTable(Post::class)), 'The other tables are sealed.');
    }

    public function testTheCheckpointsOfATableThatCannotBeSealedAreStillTimestampedAndAnchored(): void
    {
        $this->authorities = [new FakeTimestampAuthority('up')];
        $this->rebuildProvider();
        $this->writeAuthorAndPost();
        $path = sys_get_temp_dir().'/dh_auditor_bundle_anchor_'.bin2hex(random_bytes(4)).'.ndjson';
        touch($path);
        $log = new NdjsonCheckpointLog($path);
        $manager = new IntegrityManager($this->provider);
        $auditTable = $this->auditTable(Post::class);
        $logger = new MemoryLogger();

        try {
            // sealed earlier, then refused (an adoption in progress) once new entries are written
            $manager->seal($auditTable);
            $this->writeAuthorAndPost();
            $configuration = $this->provider->getConfiguration();
            $this->assertInstanceOf(Configuration::class, $configuration);
            $this->provider->getStorageServiceForEntity(Post::class)->getEntityManager()->getConnection()->executeStatement(\sprintf('UPDATE %s SET adoption = 1 WHERE audit_table = ?', $configuration->getChainTableName()), [$auditTable]);

            try {
                new SealAuditLogsHandler($this->provider, $logger, $log)(new SealAuditLogsMessage());
                $this->fail('The refused seal should fail the run.');
            } catch (\LogicException $logicException) {
                $this->assertStringContainsString('adoption', $logicException->getMessage());
            }

            $this->assertCount(1, $logger->records('Audit table "{table}" could not be sealed: {error}'));
            $checkpoints = $manager->getCheckpoints($auditTable);
            $this->assertCount(1, $checkpoints);
            $this->assertTrue($checkpoints[0]->isTimestampedBy('up'), 'The earlier checkpoints are timestamped.');
            $this->assertSame([$checkpoints[0]->id], \array_map(static fn (Checkpoint $checkpoint): ?int => $checkpoint->id, $log->read()), 'The earlier checkpoints are anchored.');
        } finally {
            @unlink($path);
        }
    }

    public function testAListenerThatFailsDoesNotStopTheOtherTables(): void
    {
        $this->authorChained = true;
        $this->authorities = [new FakeTimestampAuthority('up')];
        $this->rebuildProvider();
        $this->writeAuthorAndPost();
        $this->provider->getAuditor()->getEventDispatcher()->addListener(CheckpointCreatedEvent::class, static function (): never {
            throw new \InvalidArgumentException('Unreachable storage.');
        });
        $logger = new MemoryLogger();

        try {
            new SealAuditLogsHandler($this->provider, $logger)(new SealAuditLogsMessage());
            $this->fail('The failure should be thrown.');
        } catch (CheckpointDispatchException $checkpointDispatchException) {
            $this->assertInstanceOf(\InvalidArgumentException::class, $checkpointDispatchException->getPrevious());
            $this->assertSame('Unreachable storage.', $checkpointDispatchException->getPrevious()->getMessage());
        }

        $errors = $logger->records('Audit table "{table}" sealed up to entry {entry}, but a listener of CheckpointCreatedEvent failed: {error}');
        $this->assertCount(2, $errors, 'Both tables were tried.');
        $this->assertSame('Unreachable storage.', $errors[0]['context']['error']);
        $this->assertSame([], $logger->records('Audit table "{table}" could not be sealed: {error}'), 'The checkpoints are stored.');
        $this->assertSame([], $logger->records('Audit table "{table}" already sealed.'));
        $manager = new IntegrityManager($this->provider);
        $this->assertCount(1, $manager->getCheckpoints($this->auditTable(Author::class)));
        $this->assertCount(1, $manager->getCheckpoints($this->auditTable(Post::class)));
        $this->assertTrue($manager->getCheckpoints($this->auditTable(Author::class))[0]->isTimestampedBy('up'), 'A checkpoint whose publication failed is timestamped.');
        $this->assertTrue($manager->getCheckpoints($this->auditTable(Post::class))[0]->isTimestampedBy('up'));
    }

    public function testTheCheckpointsMissingFromTheAnchoredCopyAreAppendedToIt(): void
    {
        $path = sys_get_temp_dir().'/dh_auditor_bundle_anchor_'.bin2hex(random_bytes(4)).'.ndjson';
        $log = new NdjsonCheckpointLog($path);
        $this->writeAuthorAndPost();
        $manager = new IntegrityManager($this->provider);
        $logger = new MemoryLogger();

        try {
            // a copy that does not exist is not written again from the database, nor does it fail the run (a table
            // sealed before the copy was configured)
            $manager->seal($this->auditTable(Post::class));
            new SealAuditLogsHandler($this->provider, $logger, $log)(new SealAuditLogsMessage());
            $this->assertCount(1, $logger->records('The anchored copy of the checkpoints does not exist, although audit table "{table}" has checkpoints: create it empty to append them, unless it was deleted.'));
            $this->assertSame([], $logger->records('The checkpoints of audit table "{table}" could not be appended to the anchored copy: {error}'));
            $this->assertFalse($log->exists());

            // a copy that cannot be read fails the run
            file_put_contents($path, "not json\n");

            try {
                new SealAuditLogsHandler($this->provider, $logger, $log)(new SealAuditLogsMessage());
                $this->fail('A copy that cannot be read must fail the run.');
            } catch (InvalidArgumentException $invalidArgumentException) {
                $this->assertStringContainsString('is not JSON', $invalidArgumentException->getMessage());
            }

            $this->assertCount(1, $logger->records('The checkpoints of audit table "{table}" could not be appended to the anchored copy: {error}'));
            unlink($path);

            // the publication of the first checkpoint failed: the next run appends it, with its own
            touch($path);
            $this->writeAuthorAndPost();
            new SealAuditLogsHandler($this->provider, $logger, $log)(new SealAuditLogsMessage());
            $this->assertSame(\array_map(static fn (Checkpoint $checkpoint): ?int => $checkpoint->id, $manager->getCheckpoints($this->auditTable(Post::class))), \array_map(static fn (Checkpoint $checkpoint): ?int => $checkpoint->id, $log->read()));
            $this->assertCount(2, $log->read());
            $appended = $logger->records('{count} checkpoint(s) of audit table "{table}" missing from the anchored copy appended to it.');
            $this->assertCount(1, $appended);
            $this->assertSame(2, $appended[0]['context']['count']);
            $this->assertTrue($manager->verify($this->auditTable(Post::class), anchored: $log->read())->isValid());

            // nothing missing
            new SealAuditLogsHandler($this->provider, $logger, $log)(new SealAuditLogsMessage());
            $this->assertCount(2, $log->read());
            $this->assertCount(1, $logger->records('{count} checkpoint(s) of audit table "{table}" missing from the anchored copy appended to it.'));
        } finally {
            @unlink($path);
        }
    }

    public function testTheCheckpointsAreTimestamped(): void
    {
        $down = new FakeTimestampAuthority('down', fails: true);
        $up = new FakeTimestampAuthority('up');
        $this->authorities = [$down, $up];
        $this->rebuildProvider();
        $this->writeAuthorAndPost();
        $logger = new MemoryLogger();

        try {
            new SealAuditLogsHandler($this->provider, $logger)(new SealAuditLogsMessage());
            $this->fail('An authority that fails should fail the run.');
        } catch (TimestampException $timestampException) {
            $this->assertStringContainsString('down cannot be reached', $timestampException->getMessage());
        }

        $manager = new IntegrityManager($this->provider);
        $checkpoint = $manager->getCheckpoints($this->auditTable(Post::class))[0];
        $this->assertTrue($checkpoint->isTimestampedBy('up'), 'The other authorities timestamp the checkpoint.');
        $this->assertFalse($checkpoint->isTimestampedBy('down'));
        $this->assertCount(1, $logger->records('The checkpoints of audit table "{table}" could not all be timestamped: {error}'));
        $this->assertCount(1, $logger->records('{count} checkpoint(s) of audit table "{table}" timestamped.'));

        // The next run, with nothing new to seal, timestamps what the last one could not.
        $down->fails = false;
        new SealAuditLogsHandler($this->provider, $logger)(new SealAuditLogsMessage());
        $this->assertTrue($manager->getCheckpoints($this->auditTable(Post::class))[0]->isTimestampedBy('down'));
        $this->assertCount(1, $manager->getCheckpoints($this->auditTable(Post::class)));
    }

    public function testATableThatCannotBeTimestampedDoesNotStopTheOthers(): void
    {
        $this->authorChained = true;
        $this->authorities = [new class implements TimestampAuthorityInterface {
            public function getName(): string
            {
                return 'broken';
            }

            public function timestamp(string $hash): Timestamp
            {
                throw new \UnexpectedValueException('Unexpected answer.');
            }
        }];
        $this->rebuildProvider();
        $this->writeAuthorAndPost();
        $logger = new MemoryLogger();
        $thrown = null;

        try {
            new SealAuditLogsHandler($this->provider, $logger)(new SealAuditLogsMessage());
        } catch (\Throwable $throwable) {
            $thrown = $throwable;
        }

        $this->assertInstanceOf(\UnexpectedValueException::class, $thrown, 'The failure is thrown.');
        $this->assertCount(2, $logger->records('The checkpoints of audit table "{table}" could not be timestamped: {error}'), 'Both tables were tried.');
        $manager = new IntegrityManager($this->provider);
        $this->assertCount(1, $manager->getCheckpoints($this->auditTable(Author::class)));
        $this->assertCount(1, $manager->getCheckpoints($this->auditTable(Post::class)), 'The other tables are sealed.');
    }

    public function testSealingNeedsASigningKey(): void
    {
        $this->signingKey = null;
        $this->rebuildProvider();
        $this->writeAuthorAndPost();

        $this->expectException(\LogicException::class);

        new SealAuditLogsHandler($this->provider)(new SealAuditLogsMessage());
    }

    private function createAndInitDoctrineProvider(): void
    {
        $this->signingKey ??= (self::$keyPair ??= KeyPair::generate())->secretKey;
        $this->provider = $this->createDoctrineProvider($this->createProviderConfiguration([
            'integrity' => true,
            'integrity_signing_key' => $this->signingKey,
        ]));
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true, 'integrity' => $this->authorChained],
            Post::class => ['enabled' => true],
        ]);
    }

    private function rebuildProvider(): void
    {
        $this->tearDown();
        $this->provider = $this->createDoctrineProvider($this->createProviderConfiguration(['integrity' => true, 'integrity_signing_key' => $this->signingKey, 'integrity_timestamp_authorities' => $this->authorities]));
        $this->configureEntities();
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();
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
