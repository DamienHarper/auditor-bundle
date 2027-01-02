<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Controller;

use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use DH\AuditorBundle\Controller\ExportController;
use DH\AuditorBundle\Helper\UrlHelper;
use PHPUnit\Framework\Attributes\Small;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\AbstractBrowser;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * @internal
 *
 * @see ExportController
 */
#[Small]
final class ExportControllerTest extends WebTestCase
{
    use BlogSchemaSetupTrait;

    private AbstractBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = self::createClient();

        $this->createAndInitDoctrineProvider();
        $this->configureEntities();
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();
        $this->setupEntities();

        // Restrict Author audits to a role granted to one of the in-memory users of the test application.
        $entities = $this->provider->getConfiguration()->getEntities();
        $entities[Author::class]['roles']['view'] = ['ROLE_1', 'ROLE_2'];
        $this->provider->getConfiguration()->setEntities($entities);
    }

    public function testExportNdjsonDefaultsAllEntities(): void
    {
        $this->client->request('GET', '/audit/export');
        $response = $this->client->getResponse();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('application/x-ndjson', (string) $response->headers->get('Content-Type'));

        $content = $this->client->getInternalResponse()->getContent();
        $this->assertNotEmpty($content, 'Response body must not be empty');

        foreach (array_filter(explode("\n", mb_trim($content))) as $line) {
            $decoded = json_decode($line, true);
            $this->assertIsArray($decoded, 'Each NDJSON line must decode to an array');
            $this->assertArrayHasKey('type', $decoded);
            $this->assertArrayHasKey('object_id', $decoded);
        }
    }

    public function testExportJsonFormat(): void
    {
        $this->client->request('GET', '/audit/export?format=json');
        $response = $this->client->getResponse();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));

        $content = $this->client->getInternalResponse()->getContent();
        $decoded = json_decode($content, true);
        $this->assertIsArray($decoded, 'JSON format must return a JSON array');
        $this->assertNotEmpty($decoded, 'JSON array must not be empty');
        $this->assertArrayHasKey('type', $decoded[0]);
    }

    public function testExportCsvFormat(): void
    {
        $this->client->request('GET', '/audit/export?format=csv');
        $response = $this->client->getResponse();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));

        $content = $this->client->getInternalResponse()->getContent();
        $lines = array_filter(explode("\n", mb_trim($content)));
        $this->assertGreaterThanOrEqual(2, \count($lines), 'CSV must have at least a header row and one data row');

        $header = str_getcsv(array_values($lines)[0], escape: '');
        $this->assertContains('type', $header, 'CSV header must contain "type"');
        $this->assertContains('object_id', $header, 'CSV header must contain "object_id"');
    }

    public function testExportCsvFollowsRfc4180(): void
    {
        // the JSON of the diffs holds \" sequences: a backslash escape would leave their quotes undoubled
        $tag = new Tag();
        $tag->setTitle('say "hi" \\');

        $entityManager = $this->provider->getAuditingServiceForEntity(Tag::class)->getEntityManager();
        $entityManager->persist($tag);
        $entityManager->flush();

        $this->client->request('GET', '/audit/export?format=csv&entity='.UrlHelper::namespaceToParam(Tag::class).'&id='.$tag->getId());
        $content = $this->client->getInternalResponse()->getContent();

        $this->assertStringContainsString('say \""hi\"" \\\\', $content);
        $lines = \array_map(static fn (string $line): array => str_getcsv($line, escape: ''), explode("\n", mb_rtrim($content, "\n")));
        $this->assertCount(2, $lines);
        $row = array_combine($lines[0], $lines[1]);
        $diffs = json_decode((string) $row['diffs'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($diffs);
        $this->assertSame('say "hi" \\', $diffs['title']['new']);
    }

    public function testExportDatesAreConvertedToTheTimezoneOfTheAuditor(): void
    {
        // the entries are stored in the timezone of the auditor: a date with an offset is converted to it
        $from = new \DateTimeImmutable('-1 hour')->setTimezone(new \DateTimeZone('Pacific/Kiritimati'))->format(DATE_ATOM);
        $to = new \DateTimeImmutable('+1 hour')->setTimezone(new \DateTimeZone('Pacific/Pago_Pago'))->format(DATE_ATOM);

        $this->client->request('GET', '/audit/export?entity='.UrlHelper::namespaceToParam(Tag::class).'&from='.rawurlencode($from).'&to='.rawurlencode($to));

        $this->assertNotEmpty(array_filter(explode("\n", mb_trim($this->client->getInternalResponse()->getContent()))));
    }

    public function testExportDatesWithoutOffsetAreReadInTheTimezoneOfTheAuditor(): void
    {
        $timezone = new \DateTimeZone($this->provider->getAuditor()->getConfiguration()->timezone);
        $from = new \DateTimeImmutable('-1 hour', $timezone)->format('Y-m-d H:i:s');

        // a default timezone far from the one of the auditor must not move the date
        $defaultTimezone = date_default_timezone_get();
        date_default_timezone_set('Pacific/Pago_Pago');

        try {
            $this->client->request('GET', '/audit/export?entity='.UrlHelper::namespaceToParam(Tag::class).'&from='.rawurlencode($from));
        } finally {
            date_default_timezone_set($defaultTimezone);
        }

        $this->assertNotEmpty(array_filter(explode("\n", mb_trim($this->client->getInternalResponse()->getContent()))));
    }

    public function testExportToADateIncludesTheWholeDay(): void
    {
        // every entry of the tags in the last second of the day: the SQLite database keeps the microseconds
        $reader = new Reader($this->provider);
        $this->provider->getStorageServiceForEntity(Tag::class)->getEntityManager()->getConnection()->executeStatement(
            \sprintf('UPDATE %s SET created_at = ?', $reader->getEntityAuditTableName(Tag::class)),
            ['2026-12-31 23:59:59.500000'],
        );
        $url = '/audit/export?entity='.UrlHelper::namespaceToParam(Tag::class).'&from=2026-12-31&to=';

        $this->client->request('GET', $url.'2026-12-31');
        $lines = array_filter(explode("\n", mb_trim($this->client->getInternalResponse()->getContent())));
        $this->assertCount($reader->createQuery(Tag::class, ['page_size' => null])->count(), $lines);
        $this->assertNotEmpty($lines);

        // with a time, the date is taken as it is
        $this->client->request('GET', $url.'2026-12-31T23:59:59');
        $this->assertSame('', mb_trim($this->client->getInternalResponse()->getContent()));
    }

    public function testExportRefusesAFromDateLaterThanTheToDate(): void
    {
        $this->client->request('GET', '/audit/export?from=2026-02-01&to=2026-01-31');
        $this->assertResponseStatusCodeSame(400);

        // the same day as both bounds is the whole day
        $this->client->request('GET', '/audit/export?from=2026-01-31&to=2026-01-31');
        $this->assertResponseIsSuccessful();
    }

    public function testExportWithEntityFilter(): void
    {
        $this->login(['ROLE_1']);
        $entityParam = UrlHelper::namespaceToParam(Author::class);
        $this->client->request('GET', '/audit/export?entity='.$entityParam);
        $response = $this->client->getResponse();

        $this->assertSame(200, $response->getStatusCode());

        $content = $this->client->getInternalResponse()->getContent();
        $this->assertNotEmpty($content);

        foreach (array_filter(explode("\n", mb_trim($content))) as $line) {
            $row = json_decode($line, true);
            $this->assertIsArray($row);
            $this->assertArrayHasKey('type', $row);
            $this->assertArrayHasKey('object_id', $row);
        }
    }

    public function testExportAnonymize(): void
    {
        $this->client->request('GET', '/audit/export?anonymize=1&format=ndjson');
        $response = $this->client->getResponse();

        $this->assertSame(200, $response->getStatusCode());

        $content = $this->client->getInternalResponse()->getContent();
        $this->assertNotEmpty($content);

        foreach (array_filter(explode("\n", mb_trim($content))) as $line) {
            $row = json_decode($line, true);
            $this->assertIsArray($row);
            $this->assertNull($row['blame_id'], 'blame_id must be null when anonymized');
            $this->assertNull($row['blame_user'], 'blame_user must be null when anonymized');
        }
    }

    public function testExportReturns400ForInvalidFormat(): void
    {
        $this->client->request('GET', '/audit/export?format=xml');
        $this->assertSame(400, $this->client->getResponse()->getStatusCode());
    }

    public function testExportReturns404ForUnknownEntity(): void
    {
        $this->client->request('GET', '/audit/export?entity=No-Such-Entity-Class');
        $this->assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    public function testExportReturns404WhenAuditorIsDisabled(): void
    {
        $this->provider->getAuditor()->getConfiguration()->disable();

        $this->client->request('GET', '/audit/export?format=csv');
        $this->assertSame(404, $this->client->getResponse()->getStatusCode(), 'The export follows the viewer: no export while auditor is disabled.');
    }

    public function testExportReturns403WhenRoleDenied(): void
    {
        $this->login(['ROLE_USER']);
        $entityParam = UrlHelper::namespaceToParam(Author::class);
        $this->client->request('GET', '/audit/export?entity='.$entityParam);

        $this->assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testContentDispositionHeaderPresent(): void
    {
        $this->client->request('GET', '/audit/export');
        $disposition = $this->client->getResponse()->headers->get('Content-Disposition');

        $this->assertNotNull($disposition);
        $this->assertStringContainsString('attachment', (string) $disposition);
        $this->assertStringContainsString('audit-export-', (string) $disposition);
        $this->assertStringContainsString('.ndjson', (string) $disposition);
    }

    private function createAndInitDoctrineProvider(): void
    {
        $this->provider = self::getContainer()->get(DoctrineProvider::class);
    }

    private function login(array $roles = []): void
    {
        // Log in as a user declared in the test application's in-memory provider, so it survives the token refresh.
        [$username, $configuredRoles] = \in_array('ROLE_1', $roles, true)
            ? ['role1.user', ['ROLE_1']]
            : ['dark.vador', ['ROLE_USER']];

        $user = new InMemoryUser(
            $username,
            '$argon2id$v=19$m=65536,t=4,p=1$g1yZVCS0GJ32k2fFqBBtqw$359jLODXkhqVWtD/rf+CjiNz9r/kIvhJlenPBnW851Y',
            $configuredRoles
        );

        $this->client->loginUser($user);
    }
}
