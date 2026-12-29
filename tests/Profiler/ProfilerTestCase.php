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
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The "profiler" environment of the test application, with the tables of its two entity managers.
 *
 * @internal
 */
abstract class ProfilerTestCase extends WebTestCase
{
    protected EntityManagerInterface $entityManager;

    protected EntityManagerInterface $otherEntityManager;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel(['environment' => 'profiler']);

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

    private function entityManager(string $name): EntityManagerInterface
    {
        $registry = self::getContainer()->get('doctrine');
        $this->assertInstanceOf(ManagerRegistry::class, $registry);
        $entityManager = $registry->getManager($name);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }
}
