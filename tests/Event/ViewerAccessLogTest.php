<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Event;

use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use DH\AuditorBundle\Tests\App\Logger\MemoryLogger;
use PHPUnit\Framework\Attributes\Small;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * Access log of the viewer through the kernel: the test application enables "viewer.access_log", keeps the log
 * records in a MemoryLogger and denies, by an access_control rule, the requests from 10.9.9.9.
 *
 * @internal
 */
#[Small]
final class ViewerAccessLogTest extends WebTestCase
{
    use BlogSchemaSetupTrait;

    private const string AUTHOR_URL = '/audit/DH-Auditor-Tests-Provider-Doctrine-Fixtures-Entity-Standard-Blog-Author';

    private const string POST_URL = '/audit/DH-Auditor-Tests-Provider-Doctrine-Fixtures-Entity-Standard-Blog-Post';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = self::createClient();
        $this->client->disableReboot();

        // replays the steps of the schema trait, whose setUp() this one replaces
        $this->createAndInitDoctrineProvider();
        $this->configureEntities();
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();
        $this->setupEntities();

        $entities = $this->provider->getConfiguration()->getEntities();
        $entities[Author::class]['roles']['view'] = ['ROLE_1'];
        $this->provider->getConfiguration()->setEntities($entities);

        $this->logger()->reset();
    }

    public function testAGrantedRequestIsLogged(): void
    {
        $this->login(['ROLE_USER']);
        $this->client->request('GET', self::POST_URL, ['what' => 'update', 'who' => '42', 'q' => 'john.doe@example.com']);

        $this->assertResponseIsSuccessful();
        $this->assertSame([
            'route' => 'dh_auditor_show_entity_stream',
            'method' => 'GET',
            'route_params' => ['id' => null, 'entity' => 'DH-Auditor-Tests-Provider-Doctrine-Fixtures-Entity-Standard-Blog-Post'],
            'query' => ['what' => 'update', 'who' => '***'],
            'unknown_params' => 1,
            'status' => 200,
            'user' => 'dark.vador',
            'impersonator' => null,
            'ip' => '127.0.0.1',
        ], $this->onlyRecord());
    }

    public function testARequestDeniedByTheViewRolesIsLogged(): void
    {
        $this->login(['ROLE_USER']);
        $this->client->request('GET', self::AUTHOR_URL);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(403, $this->onlyRecord()['status']);
    }

    public function testARequestDeniedByAnAccessControlRuleIsLogged(): void
    {
        $this->login(['ROLE_USER']);
        $this->client->request('GET', self::POST_URL, server: ['REMOTE_ADDR' => '10.9.9.9']);

        $this->assertResponseStatusCodeSame(403);
        $record = $this->onlyRecord();
        $this->assertSame(403, $record['status']);
        $this->assertSame('dark.vador', $record['user']);
    }

    public function testAnAnonymousRequestDeniedByAnAccessControlRuleIsLogged(): void
    {
        $this->client->request('GET', '/audit/export', ['format' => 'csv'], server: ['REMOTE_ADDR' => '10.9.9.9']);

        $status = $this->client->getResponse()->getStatusCode();
        $this->assertGreaterThanOrEqual(400, $status);
        $record = $this->onlyRecord();
        $this->assertSame('dh_auditor_export', $record['route']);
        $this->assertSame($status, $record['status']);
        $this->assertNull($record['user']);
    }

    public function testAnExportIsLoggedWithItsEntity(): void
    {
        $this->client->request('GET', '/audit/export', ['format' => 'csv', 'entity' => 'DH-Auditor-Tests-Provider-Doctrine-Fixtures-Entity-Standard-Blog-Post', 'from' => '2026-01-01']);

        $this->assertResponseIsSuccessful();
        $record = $this->onlyRecord();
        $this->assertSame('dh_auditor_export', $record['route']);
        $this->assertSame(['format' => 'csv', 'entity' => 'DH-Auditor-Tests-Provider-Doctrine-Fixtures-Entity-Standard-Blog-Post', 'from' => '***'], $record['query']);
    }

    public function testNothingIsLoggedWhileAuditorIsDisabled(): void
    {
        $this->provider->getAuditor()->getConfiguration()->disable();
        $this->client->request('GET', self::POST_URL);

        $this->assertResponseStatusCodeSame(404);
        $this->assertSame([], $this->logger()->records('Audit viewer request: {route}'));
    }

    /**
     * @return array<mixed>
     */
    private function onlyRecord(): array
    {
        $records = $this->logger()->records('Audit viewer request: {route}');
        $this->assertCount(1, $records);
        $this->assertSame('info', $records[0]['level']);

        return $records[0]['context'];
    }

    private function logger(): MemoryLogger
    {
        $logger = self::getContainer()->get('logger');
        $this->assertInstanceOf(MemoryLogger::class, $logger);

        return $logger;
    }

    /**
     * @param list<string> $roles
     */
    private function login(array $roles): void
    {
        // the password of the user of the test application: a token with another one is refreshed to no user
        $this->client->loginUser(new InMemoryUser('dark.vador', '$argon2id$v=19$m=65536,t=4,p=1$g1yZVCS0GJ32k2fFqBBtqw$359jLODXkhqVWtD/rf+CjiNz9r/kIvhJlenPBnW851Y', $roles));
    }

    private function createAndInitDoctrineProvider(): void
    {
        $provider = self::getContainer()->get(DoctrineProvider::class);
        $this->assertInstanceOf(DoctrineProvider::class, $provider);
        $this->provider = $provider;
    }
}
