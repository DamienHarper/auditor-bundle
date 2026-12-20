<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Controller;

use DH\Auditor\History\HistoryItem;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointKind;
use DH\Auditor\Integrity\IntegrityStatus;
use DH\Auditor\Integrity\SignatureStatus;
use DH\Auditor\Integrity\VerificationRecord;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Provider\Doctrine\Persistence\Schema\SchemaManager;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Comment;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use DH\AuditorBundle\Viewer\IntegrityStatuses;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\AbstractBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Twig\Environment;

/**
 * Integrity of the chained audit tables in the viewer: badges of the overview, panel of the entity stream, sealed
 * actions.
 *
 * @internal
 */
#[Small]
final class ViewerIntegrityTest extends WebTestCase
{
    use BlogSchemaSetupTrait;

    private const string POST_URL = '/audit/DH-Auditor-Tests-Provider-Doctrine-Fixtures-Entity-Standard-Blog-Post';

    private const string TAG_URL = '/audit/DH-Auditor-Tests-Provider-Doctrine-Fixtures-Entity-Standard-Blog-Tag';

    private AbstractBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = self::createClient();
        $this->client->disableReboot();
        self::getContainer()->get('cache.app')->clear();

        $this->createAndInitDoctrineProvider();
        $this->configureEntities();
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();
        $this->setupEntities();
        $this->client->loginUser(new InMemoryUser('dark.vador', null, ['ROLE_USER']));
    }

    public function testTheOverviewListsTheChainedTables(): void
    {
        $manager = new IntegrityManager($this->provider);
        $manager->recordVerification($manager->verify($this->auditTable(Post::class)));

        $crawler = $this->client->request('GET', '/audit');

        $this->assertResponseIsSuccessful();
        $tables = $crawler->filter('[data-dh-auditor-integrity-table]');
        $this->assertSame([$this->auditTable(Comment::class), $this->auditTable(Post::class)], $tables->each(static fn (Crawler $node): string => (string) $node->attr('data-dh-auditor-integrity-table')), 'Author and Tag are not chained');
        $this->assertSame(['not_verified', 'verified'], $tables->filter('[data-dh-auditor-integrity]')->each(static fn (Crawler $node): string => (string) $node->attr('data-dh-auditor-integrity')));
        $this->assertStringContainsString('Last seal never', $tables->eq(1)->text(), 'nothing sealed yet');
    }

    public function testAFailedVerificationIsShown(): void
    {
        $this->connection()->executeStatement('UPDATE '.$this->auditTable(Post::class)." SET blame_id = '666'");
        $manager = new IntegrityManager($this->provider);
        $manager->recordVerification($manager->verify($this->auditTable(Post::class)));

        $crawler = $this->client->request('GET', self::POST_URL);

        $this->assertResponseIsSuccessful();
        $panel = $crawler->filter('[data-dh-auditor-integrity-panel]');
        $this->assertCount(1, $panel);
        $this->assertSame('failed', $panel->filter('[data-dh-auditor-integrity]')->attr('data-dh-auditor-integrity'));
        $this->assertStringContainsString('modified_entry', $panel->text());
    }

    public function testTheActionsCoveredByTheLastSealAreMarked(): void
    {
        $table = $this->auditTable(Post::class);
        $manager = new IntegrityManager($this->provider);
        $manager->recordVerification($manager->verify($table));
        // the last entry of the table so far is sealed (a seal written as IntegrityManager::seal() would, without key)
        $last = $this->connection()->fetchAssociative('SELECT id, hash FROM '.$table.' ORDER BY id DESC LIMIT 1');
        \assert(\is_array($last));
        $this->connection()->insert($this->provider->getConfiguration()->getCheckpointTableName(), new Checkpoint($table, CheckpointKind::Seal, (int) $last['id'], (string) $last['hash'], null, new \DateTimeImmutable())->toRow());
        // then a change written after the seal
        $entityManager = $this->provider->getStorageServiceForEntity(Post::class)->getEntityManager();
        $post = $entityManager->getRepository(Post::class)->findOneBy([]);
        $this->assertInstanceOf(Post::class, $post);
        $entityManager->persist($post->setTitle('Changed after the seal'));
        $entityManager->flush();

        $crawler = $this->client->request('GET', self::POST_URL);

        $this->assertResponseIsSuccessful();
        $rows = $crawler->filter('[data-dh-auditor-action]');
        $sealed = $rows->each(static fn (Crawler $row): bool => $row->filter('[data-dh-auditor-sealed]')->count() > 0);
        $this->assertFalse($sealed[0], 'the most recent action was written after the seal');
        $this->assertNotContains(false, \array_slice($sealed, 1), 'every action before it is sealed');
        $this->assertStringContainsString('1 entry since', $crawler->filter('[data-dh-auditor-integrity-panel]')->text());
    }

    public function testAnEntryNamedByTheRootOfItsSingleTableInheritanceIsSealed(): void
    {
        $table = $this->auditTable(Post::class);
        $manager = new IntegrityManager($this->provider);
        $manager->recordVerification($manager->verify($table));
        $last = $this->connection()->fetchAssociative('SELECT id, hash FROM '.$table.' ORDER BY id DESC LIMIT 1');
        \assert(\is_array($last));
        $this->connection()->insert($this->provider->getConfiguration()->getCheckpointTableName(), new Checkpoint($table, CheckpointKind::Seal, (int) $last['id'], (string) $last['hash'], null, new \DateTimeImmutable())->toRow());
        // the readers that merge audit tables name an entry by the root of its hierarchy, which may not be audited
        $entry = Entry::fromArray(['id' => (int) $last['id'], 'entity' => 'App\Entity\NotAudited', 'schema_version' => 2, 'type' => 'update', 'object_id' => '1', 'diffs' => json_encode(['source' => ['class' => Post::class, 'id' => '1'], 'changes' => []], JSON_THROW_ON_ERROR), 'created_at' => new \DateTimeImmutable()]);
        $item = new HistoryItem('t', [$entry]);
        $statuses = new IntegrityStatuses(new Reader($this->provider));

        $this->assertInstanceOf(\DateTimeImmutable::class, $statuses->sealedAt($item, $statuses->ofItems([$item])));
        // from the statuses of every entity (the overview): none read again
        $this->assertArrayHasKey('App\Entity\NotAudited', $statuses->ofItems([$item], $statuses->all(), complete: true));
        $this->assertSame([], $statuses->ofItems([$item], [], complete: true));
    }

    public function testAnEntityThatIsNotChainedHasNoPanel(): void
    {
        $crawler = $this->client->request('GET', self::TAG_URL);

        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('[data-dh-auditor-integrity-panel]'));
    }

    public function testAVerificationOlderThanTwoScheduledRunsIsLate(): void
    {
        $statuses = new IntegrityStatuses(new Reader($this->provider), verifySchedule: '0 3 * * *');
        $manager = new IntegrityManager($this->provider);
        $manager->recordVerification($manager->verify($this->auditTable(Post::class)), verifiedAt: new \DateTimeImmutable('2026-12-01 03:00:10', new \DateTimeZone('UTC')));
        $status = $statuses->of(Post::class);
        $this->assertInstanceOf(IntegrityStatus::class, $status);

        $this->assertFalse($statuses->isLate($status, new \DateTimeImmutable('2026-12-03 03:01:00', new \DateTimeZone('UTC'))), 'one run missed, the next one in progress');
        $this->assertTrue($statuses->isLate($status, new \DateTimeImmutable('2026-12-04 03:01:00', new \DateTimeZone('UTC'))), 'two runs missed');
        $this->assertFalse(new IntegrityStatuses(new Reader($this->provider))->isLate($status, new \DateTimeImmutable('2027-01-01')), 'no schedule');
    }

    public function testTheEntityStreamTellsALateVerification(): void
    {
        $manager = new IntegrityManager($this->provider);
        $manager->recordVerification($manager->verify($this->auditTable(Post::class)), verifiedAt: new \DateTimeImmutable('-3 days'));
        self::getContainer()->set(IntegrityStatuses::class, new IntegrityStatuses(new Reader($this->provider), verifySchedule: '0 3 * * *'));

        $crawler = $this->client->request('GET', self::POST_URL);

        $this->assertResponseIsSuccessful();
        $this->assertSame('verified late', $crawler->filter('[data-dh-auditor-integrity-panel] [data-dh-auditor-integrity]')->attr('data-dh-auditor-integrity'));
    }

    /**
     * Each state has its badge, a late verification its warning (tones of the helper of the views).
     */
    #[TestWith([null, SignatureStatus::Unsigned, false, 'not_verified', 'dh:bg-dh-muted', 'Not verified'])]
    #[TestWith([true, SignatureStatus::Valid, false, 'verified', 'dh:bg-dh-create', 'Verified'])]
    #[TestWith([true, SignatureStatus::Valid, true, 'verified late', 'dh:bg-dh-warning', 'Verified · Late'])]
    #[TestWith([false, SignatureStatus::Valid, false, 'failed', 'dh:bg-dh-delete', 'Violations'])]
    #[TestWith([false, SignatureStatus::Valid, true, 'failed late', 'dh:bg-dh-delete', 'Violations · Late'])]
    #[TestWith([true, SignatureStatus::Invalid, false, 'untrusted', 'dh:bg-dh-warning', 'Untrusted record'])]
    #[TestWith([true, SignatureStatus::UnknownKey, false, 'untrusted', 'dh:bg-dh-warning', 'Untrusted record'])]
    public function testEachStateHasItsBadge(?bool $valid, SignatureStatus $signature, bool $late, string $state, string $tone, string $label): void
    {
        $record = null === $valid ? null : new VerificationRecord('posts_audit', new \DateTimeImmutable(), $valid, $valid ? 0 : 1, 3, 3, str_repeat('0', 64));
        $twig = self::getContainer()->get('twig');
        $this->assertInstanceOf(Environment::class, $twig);

        $html = $twig->createTemplate("{% import '@DHAuditor/Audit/helpers/integrity.html.twig' as integrity %}{{ integrity.badge(status, late) }}")
            ->render(['status' => new IntegrityStatus(Post::class, 'posts_audit', $record, $signature), 'late' => $late])
        ;
        $badge = new Crawler($html)->filter('[data-dh-auditor-integrity]');

        $this->assertSame($state, $badge->attr('data-dh-auditor-integrity'));
        $this->assertStringContainsString($tone, (string) $badge->attr('class'));
        $this->assertSame($label, $badge->text());
        $this->assertSame($late, str_contains((string) $badge->attr('title'), 'older than two runs'));
    }

    public function testTheCountsAreFormattedInTheLocale(): void
    {
        $record = new VerificationRecord('posts_audit', new \DateTimeImmutable(), false, 1_234, 12_345, 3, str_repeat('0', 64));
        $twig = self::getContainer()->get('twig');
        $this->assertInstanceOf(Environment::class, $twig);

        // the locale of the request, set by the LocaleListener of Symfony
        $locale = \Locale::getDefault();
        \Locale::setDefault('en');

        try {
            $html = $twig->createTemplate("{% import '@DHAuditor/Audit/helpers/integrity.html.twig' as integrity %}{{ integrity.facts(status) }}")
                ->render(['status' => new IntegrityStatus(Post::class, 'posts_audit', $record, SignatureStatus::Valid, unsealedEntries: 2_345)])
            ;
        } finally {
            \Locale::setDefault($locale);
        }

        $text = new Crawler($html)->text();

        $this->assertStringContainsString('1,234 violations', $text);
        $this->assertStringContainsString('12,345 entries verified', $text);
        $this->assertStringContainsString('2,345 entries since', $text);
    }

    public function testTheIntegrityCanBeHidden(): void
    {
        $statuses = new IntegrityStatuses(new Reader($this->provider), enabled: false);

        $this->assertSame([], $statuses->all());
        $this->assertNull($statuses->of(Post::class));
    }

    public function testWithoutTheVerificationTableThePagesShowNoIntegrity(): void
    {
        // the schema of a new version not updated yet
        $this->connection()->executeStatement('DROP TABLE '.$this->provider->getConfiguration()->getVerificationTableName());

        $crawler = $this->client->request('GET', '/audit');
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('[data-dh-auditor-integrity-tables]'));

        $crawler = $this->client->request('GET', self::POST_URL);
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('[data-dh-auditor-integrity-panel]'));
    }

    public function testNoStatusForAnEntityNotReadable(): void
    {
        $statuses = new IntegrityStatuses(new Reader($this->provider));
        $this->assertNull($statuses->of('App\Entity\Unknown'), 'not audited');

        $this->provider->getAuditor()->getConfiguration()->setRoleChecker(static fn (string $entity): bool => Post::class !== $entity);
        $this->assertNull($statuses->of(Post::class), 'not readable');
        $this->assertInstanceOf(IntegrityStatus::class, $statuses->of(Comment::class));
    }

    private function createAndInitDoctrineProvider(): void
    {
        $this->provider = self::getContainer()->get(DoctrineProvider::class);
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true],
            Post::class => ['enabled' => true, 'integrity' => true],
            Comment::class => ['enabled' => true, 'integrity' => true],
            Tag::class => ['enabled' => true],
        ]);
    }

    private function auditTable(string $entity): string
    {
        $table = new SchemaManager($this->provider)->resolveAuditTableName($entity, $this->provider->getConfiguration());
        \assert(\is_string($table));

        return $table;
    }

    private function connection(): Connection
    {
        return $this->provider->getStorageServiceForEntity(Post::class)->getEntityManager()->getConnection();
    }
}
