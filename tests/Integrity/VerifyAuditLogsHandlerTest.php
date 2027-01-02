<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Integrity;

use DH\Auditor\Event\ChainVerifiedEvent;
use DH\Auditor\Event\CheckpointCreatedEvent;
use DH\Auditor\Integrity\Anchor\NdjsonCheckpointLog;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\IntegrityReport;
use DH\Auditor\Integrity\KeyPair;
use DH\Auditor\Integrity\VerificationRecord;
use DH\Auditor\Integrity\Violation;
use DH\Auditor\Integrity\ViolationKind;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Provider\Doctrine\Persistence\Schema\SchemaManager;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\DefaultSchemaSetupTrait;
use DH\AuditorBundle\Integrity\VerifyAuditLogsHandler;
use DH\AuditorBundle\Integrity\VerifyAuditLogsMessage;
use DH\AuditorBundle\Tests\App\Logger\MemoryLogger;
use Doctrine\DBAL\Exception as DBALException;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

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

        $this->assertSame([$this->auditTable(Author::class), $this->auditTable(Post::class)], \array_map(static fn (IntegrityReport $report): string => $report->auditTable, $reports));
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

    public function testEachVerificationIsRecordedAndGivenToTheEvent(): void
    {
        $this->writeAuthorAndPost();
        $dispatcher = new EventDispatcher();
        $records = [];
        $dispatcher->addListener(ChainVerifiedEvent::class, static function (ChainVerifiedEvent $event) use (&$records): void {
            $records[$event->report->auditTable] = $event->record;
        });

        new VerifyAuditLogsHandler($this->provider, $dispatcher)(new VerifyAuditLogsMessage());

        $manager = new IntegrityManager($this->provider);
        foreach ([Author::class, Post::class] as $entity) {
            $record = $records[$this->auditTable($entity)] ?? null;
            $this->assertInstanceOf(VerificationRecord::class, $record);
            $this->assertTrue($record->valid);
            $this->assertNotNull($record->signature, 'signed with the signing key');
            $this->assertSame($record->id, $manager->getLastVerification($this->auditTable($entity))?->id);
        }

        // off: nothing stored, no record in the event
        $records = [];
        new VerifyAuditLogsHandler($this->provider, $dispatcher, record: false)(new VerifyAuditLogsMessage());
        $this->assertSame([$this->auditTable(Author::class) => null, $this->auditTable(Post::class) => null], $records);
    }

    public function testATableThatCannotBeVerifiedIsRecordedAsSuch(): void
    {
        $this->writeAuthorAndPost();
        $connection = $this->provider->getStorageServiceForEntity(Author::class)->getEntityManager()->getConnection();
        $connection->executeStatement('DROP TABLE '.$this->auditTable(Author::class));

        try {
            new VerifyAuditLogsHandler($this->provider, new EventDispatcher())(new VerifyAuditLogsMessage());
        } catch (DBALException) {
        }

        $record = new IntegrityManager($this->provider)->getLastVerification($this->auditTable(Author::class));
        $this->assertInstanceOf(VerificationRecord::class, $record);
        $this->assertFalse($record->valid);
        $this->assertSame(['unverifiable' => 1], $record->violations);
    }

    public function testARecordThatCannotBeStoredFailsTheRun(): void
    {
        $this->writeAuthorAndPost();
        $connection = $this->provider->getStorageServiceForEntity(Author::class)->getEntityManager()->getConnection();
        $connection->executeStatement('DROP TABLE '.$this->provider->getConfiguration()->getVerificationTableName());
        $logger = new MemoryLogger();
        $dispatcher = new EventDispatcher();
        $reports = [];
        $dispatcher->addListener(ChainVerifiedEvent::class, static function (ChainVerifiedEvent $event) use (&$reports): void {
            $reports[] = [$event->report->auditTable, $event->record];
        });
        $thrown = null;

        try {
            new VerifyAuditLogsHandler($this->provider, $dispatcher, logger: $logger)(new VerifyAuditLogsMessage());
        } catch (\Throwable $throwable) {
            $thrown = $throwable;
        }

        $this->assertInstanceOf(DBALException::class, $thrown, 'The first failure is thrown, once every table is verified.');
        $this->assertSame([[$this->auditTable(Author::class), null], [$this->auditTable(Post::class), null]], $reports, 'Every table is verified and dispatched.');
        $failures = $logger->records('The verification of audit table "{table}" could not be recorded: {error}');
        $this->assertCount(2, $failures);
        $this->assertSame($thrown, $failures[0]['context']['exception']);
    }

    public function testWithTheVerifyKeysOnlyTheRunFailsWithoutRetry(): void
    {
        $this->writeAuthorAndPost();
        $logger = new MemoryLogger();

        try {
            new VerifyAuditLogsHandler($this->provider, new EventDispatcher(), logger: $logger)(new VerifyAuditLogsMessage());
            $this->fail('The run is expected to fail.');
        } catch (UnrecoverableMessageHandlingException $exception) {
            $this->assertInstanceOf(\LogicException::class, $exception->getPrevious());
        }

        $this->assertCount(2, $logger->records('Audit table "{table}" verified: {entries} entries, no violation.'), 'Every table is verified.');
    }

    public function testWithTheVerifyKeysOnlyTheRunIsNotRetriedAfterAnotherFailure(): void
    {
        $this->writeAuthorAndPost();
        // the first table cannot be verified: its error comes first
        $connection = $this->provider->getStorageServiceForEntity(Author::class)->getEntityManager()->getConnection();
        $connection->executeStatement('DROP TABLE '.$this->auditTable(Author::class));

        try {
            new VerifyAuditLogsHandler($this->provider, new EventDispatcher(), logger: new MemoryLogger())(new VerifyAuditLogsMessage());
            $this->fail('The run is expected to fail.');
        } catch (UnrecoverableMessageHandlingException $exception) {
            $this->assertInstanceOf(\LogicException::class, $exception->getPrevious());
        }
    }

    public function testTheCheckpointsAreComparedWithTheAnchoredCopy(): void
    {
        $path = sys_get_temp_dir().'/dh_auditor_bundle_anchor_'.bin2hex(random_bytes(4)).'.ndjson';
        touch($path);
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
            $this->assertTrue($manager->getLastVerification($this->auditTable(Post::class))?->anchored, 'recorded as compared with the anchored copy');

            // a copy not created yet: nothing to compare for a table without checkpoint
            unlink($path);
            $reports = [];
            $dispatcher = new EventDispatcher();
            $dispatcher->addListener(ChainVerifiedEvent::class, static function (ChainVerifiedEvent $event) use (&$reports): void {
                $reports[] = $event->report;
            });
            new VerifyAuditLogsHandler($this->provider, $dispatcher, anchor: $log, logger: $logger)(new VerifyAuditLogsMessage());
            $tables = \count($manager->getChainedTables());
            $this->assertCount($tables, $reports);
            $this->assertTrue(array_all($reports, static fn (IntegrityReport $report): bool => $report->isValid()));

            // and fails for a table that has some, which is still verified
            touch($path);
            $manager->seal($this->auditTable(Post::class));
            unlink($path);
            new VerifyAuditLogsHandler($this->provider, $dispatcher, anchor: $log, logger: $logger)(new VerifyAuditLogsMessage());
            $this->assertCount(2 * $tables, $reports, 'The tables are verified.');
            $violations = static fn (array $reports): array => array_combine(
                \array_map(static fn (IntegrityReport $report): string => $report->auditTable, $reports),
                \array_map(static fn (IntegrityReport $report): array => \array_map(static fn (Violation $violation): string => $violation->kind->value.': '.$violation->message, $report->getViolations()), $reports),
            );
            $missing = $violations(\array_slice($reports, $tables, $tables));
            $this->assertSame(['anchor_unavailable: The anchored copy of the checkpoints does not exist, although the table has checkpoints: they were never published, or the copy was deleted.'], $missing[$this->auditTable(Post::class)]);
            unset($missing[$this->auditTable(Post::class)]);
            $this->assertSame([], array_merge(...array_values($missing)), 'A table without checkpoint has nothing to compare.');
            $errors = $logger->records('Audit table "{table}" failed its verification: {violation_count} violation(s).');
            $this->assertSame('anchor_unavailable', end($errors)['context']['violations'][0]['kind'] ?? null);

            // a copy that cannot be read: the tables are verified without it
            file_put_contents($path, "not json\n");
            new VerifyAuditLogsHandler($this->provider, $dispatcher, anchor: $log, logger: $logger)(new VerifyAuditLogsMessage());
            $this->assertCount(3 * $tables, $reports, 'The tables are verified.');
            $this->assertSame(array_fill(0, $tables, ['anchor_unavailable: The anchored copy of the checkpoints cannot be read: the table was verified without it.']), array_values($violations(\array_slice($reports, 2 * $tables))));
            $unreadable = $logger->records('The anchored copy of the checkpoints could not be read, the tables are verified without it: {error}');
            $this->assertCount(1, $unreadable);
            $this->assertStringContainsString('is not JSON', (string) $unreadable[0]['context']['error']);

            // a copy that holds the checkpoints
            file_put_contents($path, '');
            foreach ($manager->getCheckpoints($this->auditTable(Post::class)) as $published) {
                $log->publish($published);
            }

            new VerifyAuditLogsHandler($this->provider, $dispatcher, anchor: $log, logger: $logger)(new VerifyAuditLogsMessage());
            $this->assertSame(array_fill(0, $tables, []), array_values($violations(\array_slice($reports, 3 * $tables))));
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

        $dispatcher = new EventDispatcher();
        $reports = [];
        $dispatcher->addListener(ChainVerifiedEvent::class, static function (ChainVerifiedEvent $event) use (&$reports): void {
            $reports[] = $event->report;
        });
        $thrown = null;

        try {
            new VerifyAuditLogsHandler($this->provider, $dispatcher, logger: $logger)(new VerifyAuditLogsMessage());
        } catch (\Throwable $throwable) {
            $thrown = $throwable;
        }

        $this->assertInstanceOf(DBALException::class, $thrown, 'The failure of a table is thrown.');
        $this->assertCount(1, $logger->records('Audit table "{table}" could not be verified: {error}'));
        $this->assertCount(1, $logger->records('Audit table "{table}" verified: {entries} entries, no violation.'), 'The other tables are verified.');
        // reported as unverifiable in the event, so that the listeners that alert on a violation alert on it
        $this->assertSame([$this->auditTable(Author::class), $this->auditTable(Post::class)], \array_map(static fn (IntegrityReport $report): string => $report->auditTable, $reports));
        $this->assertFalse($reports[0]->isValid());
        $this->assertSame(ViolationKind::Unverifiable, $reports[0]->getViolations()[0]->kind);
        $this->assertSame('The table could not be verified: '.$thrown->getMessage(), $reports[0]->getViolations()[0]->message);
        $this->assertTrue($reports[1]->isValid());
    }

    public function testAListenerThatFailsDoesNotStopTheVerificationOfTheOthers(): void
    {
        $this->writeAuthorAndPost();
        $logger = new MemoryLogger();
        $dispatcher = new EventDispatcher();
        $reports = [];
        $alerts = [];
        $dispatcher->addListener(ChainVerifiedEvent::class, static function (ChainVerifiedEvent $event) use (&$reports): void {
            $reports[] = $event->report->auditTable;
        });
        // an alert that cannot be sent, for each table
        $dispatcher->addListener(ChainVerifiedEvent::class, static function (ChainVerifiedEvent $event) use (&$alerts): never {
            $alerts[] = $alert = new \RuntimeException('Unreachable alerting for '.$event->report->auditTable.'.');

            throw $alert;
        });

        $thrown = null;

        try {
            new VerifyAuditLogsHandler($this->provider, $dispatcher, logger: $logger)(new VerifyAuditLogsMessage());
        } catch (\Throwable $throwable) {
            $thrown = $throwable;
        }

        $this->assertSame([$this->auditTable(Author::class), $this->auditTable(Post::class)], $reports, 'Every table is verified.');
        $this->assertCount(2, $alerts);
        $this->assertSame($alerts[0], $thrown, 'The first failure is thrown.');
        $failures = $logger->records('A listener of ChainVerifiedEvent failed for audit table "{table}": {error}');
        $this->assertCount(2, $failures);
        $this->assertSame('error', $failures[0]['level']);
        $this->assertSame($this->auditTable(Author::class), $failures[0]['context']['table']);
        $this->assertSame($alerts[0], $failures[0]['context']['exception']);
    }

    public function testOnlyTheFirstFindingsAreLogged(): void
    {
        $entityManager = $this->provider->getStorageServiceForEntity(Post::class)->getEntityManager();
        $author = new Author()->setFullname('John')->setEmail('john@example.com');
        $entityManager->persist($author);
        for ($i = 0; $i <= VerifyAuditLogsHandler::LOGGED_FINDINGS; ++$i) {
            $entityManager->persist(new Post()->setTitle('Post '.$i)->setBody('Body')->setCreatedAt(new \DateTimeImmutable())->setAuthor($author));
        }

        $entityManager->flush();
        $entityManager->getConnection()->executeStatement('UPDATE '.$this->auditTable(Post::class)." SET blame_id = '666'");
        $logger = new MemoryLogger();
        $reports = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ChainVerifiedEvent::class, static function (ChainVerifiedEvent $event) use (&$reports): void {
            $reports[] = $event->report;
        });

        new VerifyAuditLogsHandler($this->provider, $dispatcher, logger: $logger)(new VerifyAuditLogsMessage());

        $errors = $logger->records('Audit table "{table}" failed its verification: {violation_count} violation(s).');
        $this->assertCount(1, $errors);
        $this->assertSame(VerifyAuditLogsHandler::LOGGED_FINDINGS + 1, $errors[0]['context']['violation_count']);
        $this->assertCount(VerifyAuditLogsHandler::LOGGED_FINDINGS, $errors[0]['context']['violations'], 'The first violations only.');
        $this->assertCount(VerifyAuditLogsHandler::LOGGED_FINDINGS + 1, $reports[1]->getViolations(), 'The event has them all.');
    }

    public function testTheVerificationMayStartAtTheLastSeal(): void
    {
        $this->writeAuthorAndPost();
        $this->assertInstanceOf(Checkpoint::class, new IntegrityManager($this->provider)->seal($this->auditTable(Post::class)));
        // an entry before the seal is modified: only a verification of the whole table finds it
        $connection = $this->provider->getStorageServiceForEntity(Post::class)->getEntityManager()->getConnection();
        $connection->executeStatement('UPDATE '.$this->auditTable(Post::class)." SET blame_id = '666' WHERE id = (SELECT MIN(id) FROM ".$this->auditTable(Post::class).')');
        $logger = new MemoryLogger();

        new VerifyAuditLogsHandler($this->provider, new EventDispatcher(), fromLastSeal: true, logger: $logger)(new VerifyAuditLogsMessage());
        $this->assertCount(2, $logger->records('Audit table "{table}" verified: {entries} entries, no violation.'));
        $manager = new IntegrityManager($this->provider);
        $this->assertTrue($manager->getLastVerification($this->auditTable(Post::class))?->fromLastSeal);
        $this->assertFalse($manager->getLastVerification($this->auditTable(Author::class))?->fromLastSeal, 'No seal to start from.');

        new VerifyAuditLogsHandler($this->provider, new EventDispatcher(), logger: $logger)(new VerifyAuditLogsMessage());
        $this->assertCount(1, $logger->records('Audit table "{table}" failed its verification: {violation_count} violation(s).'));
    }

    private function createAndInitDoctrineProvider(): void
    {
        $keyPair = self::$keyPair ??= KeyPair::generate();
        $this->provider = $this->createDoctrineProvider($this->createProviderConfiguration([
            'integrity' => true,
        ] + (str_starts_with($this->name(), 'testWithTheVerifyKeysOnly') ? ['integrity_verify_keys' => [$keyPair->publicKey]] : ['integrity_signing_key' => $keyPair->secretKey])));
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
