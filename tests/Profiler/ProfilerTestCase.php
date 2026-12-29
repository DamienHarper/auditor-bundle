<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Profiler;

use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Schema\SchemaManager;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\AuditorBundle\Profiler\AuditorDataCollector;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpKernel\Profiler\Profile;

/**
 * The "profiler" environment of the test application (or the one of ENVIRONMENT), with the tables of its two entity managers.
 *
 * @internal
 */
abstract class ProfilerTestCase extends WebTestCase
{
    protected const string ENVIRONMENT = 'profiler';

    protected EntityManagerInterface $entityManager;

    protected EntityManagerInterface $otherEntityManager;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel(['environment' => static::ENVIRONMENT]);

        $this->entityManager = $this->entityManager('default');
        $this->otherEntityManager = $this->entityManager('audits');
        foreach ([$this->entityManager, $this->otherEntityManager] as $entityManager) {
            $schemaTool = new SchemaTool($entityManager);
            $schemaTool->dropDatabase();
            $schemaTool->createSchema($entityManager->getMetadataFactory()->getAllMetadata());
        }

        new SchemaManager($this->provider())->updateAuditSchema();
    }

    protected function tearDown(): void
    {
        new SchemaTool($this->entityManager)->dropDatabase();
        new SchemaTool($this->otherEntityManager)->dropDatabase();

        parent::tearDown();
    }

    protected function provider(): DoctrineProvider
    {
        $provider = self::getContainer()->get(DoctrineProvider::class);
        $this->assertInstanceOf(DoctrineProvider::class, $provider);

        return $provider;
    }

    protected function collector(): AuditorDataCollector
    {
        $collector = self::getContainer()->get(AuditorDataCollector::class);
        $this->assertInstanceOf(AuditorDataCollector::class, $collector);
        $collector->lateCollect();

        return $collector;
    }

    protected function persistPost(string $title = 'A post'): Post
    {
        $post = new Post()->setTitle($title)->setBody('A body')->setCreatedAt(new \DateTimeImmutable('2026-01-01'));
        $this->entityManager->persist($post);

        return $post;
    }

    protected function profile(string $query): Crawler
    {
        [$client, $token] = $this->request();
        $crawler = $client->request('GET', '/_profiler/'.$token.'?'.$query);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    protected function toolbar(): Crawler
    {
        [$client, $token] = $this->request();
        $crawler = $client->request('GET', '/_wdt/'.$token);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /**
     * A request handled by the kernel that ran the flushes of the test: its profile has them.
     *
     * @return array{KernelBrowser, string}
     */
    protected function request(): array
    {
        $client = self::getContainer()->get('test.client');
        $this->assertInstanceOf(KernelBrowser::class, $client);
        self::getClient($client);
        $client->request('GET', '/nowhere');
        $profile = $client->getProfile();
        $this->assertNotFalse($profile);
        $this->assertInstanceOf(Profile::class, $profile);
        $this->assertInstanceOf(AuditorDataCollector::class, $profile->getCollector('dh_auditor'));

        return [$client, $profile->getToken()];
    }

    private function entityManager(string $name): EntityManagerInterface
    {
        $registry = self::getContainer()->get('doctrine');
        $this->assertInstanceOf(ManagerRegistry::class, $registry);
        $entityManager = $registry->getManager($name);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }
}
