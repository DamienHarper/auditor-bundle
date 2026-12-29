<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\DependencyInjection;

use DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware\AuditorDriver;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Schema\SchemaManager;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use DH\Auditor\Tests\Provider\Doctrine\Traits\ReaderTrait;
use DH\AuditorBundle\DHAuditorBundle;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Nyholm\BundleTest\TestKernel;
use PHPUnit\Framework\Attributes\Small;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * The `direct_queries` option of the Doctrine provider: a statement run before anything builds the provider (a request
 * that only runs DQL or SQL) builds it, so that it is reported or audited.
 *
 * @internal
 */
#[Small]
final class DirectQueriesConfigurationTest extends KernelTestCase
{
    use ReaderTrait;

    private ?DoctrineProvider $provider = null;

    protected function tearDown(): void
    {
        if ($this->provider instanceof DoctrineProvider) {
            foreach ($this->provider->getAuditingServices() as $service) {
                new SchemaTool($service->getEntityManager())->dropDatabase();
            }
        }

        parent::tearDown();
    }

    public function testADirectQueryRunBeforeTheProviderIsBuiltIsAudited(): void
    {
        $this->setUpSchemas('audit');

        $this->reboot('audit');
        // SQL: a DQL statement would load the metadata, whose listener builds the provider
        $this->entityManager()->getConnection()->executeStatement("UPDATE tag SET title = 'direct'");

        $this->assertTrue(self::getContainer()->initialized(DoctrineProvider::class), 'The statement built the provider.');
        $entries = $this->createReader($this->doctrineProvider())->createQuery(Tag::class)->execute();
        $this->assertCount(1, $entries);
        $this->assertSame('update', $entries[0]->type);
        $this->assertTrue($entries[0]->isDirect());
        $this->assertSame(['new' => 'direct', 'old' => 'tag'], $entries[0]->getDiffs()['title']);
    }

    public function testWarnBuildsTheProviderToo(): void
    {
        $this->setUpSchemas('warn');

        $this->reboot('warn');
        $this->entityManager()->getConnection()->executeStatement("UPDATE tag SET title = 'direct'");

        $this->assertTrue(self::getContainer()->initialized(DoctrineProvider::class), 'The statement built the provider.');
    }

    /**
     * The statement builds the provider, which reads the options of the entities and stops the watching.
     */
    public function testIgnoreAuditsNothing(): void
    {
        $this->setUpSchemas('ignore');

        $this->reboot('ignore');
        $connection = $this->entityManager()->getConnection();
        $connection->executeStatement("UPDATE tag SET title = 'direct'");

        $driver = $this->doctrineProvider()->getDoctrineSubscriber()->getWrappedDriver($connection->getDriver());
        $this->assertInstanceOf(AuditorDriver::class, $driver);
        $this->assertSame($this->doctrineProvider()->getDirectQueryAuditor(), $driver->getDirectQueryAuditor(), 'The provider was built at the first statement that may write.');
        $this->assertCount(0, $this->createReader($this->doctrineProvider())->createQuery(Tag::class)->execute());
    }

    /**
     * An entity sets its own mode while the provider ignores the direct queries.
     */
    public function testAnEntityAuditedWhileTheProviderIgnores(): void
    {
        $this->setUpSchemas('entity');

        $this->reboot('entity');
        $this->entityManager()->getConnection()->executeStatement("UPDATE tag SET title = 'direct'");

        $entries = $this->createReader($this->doctrineProvider())->createQuery(Tag::class)->execute();
        $this->assertCount(1, $entries);
        $this->assertTrue($entries[0]->isDirect());
    }

    public function testAnInvalidModeOfAnEntity(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains(\sprintf('The "direct_queries" option of entity "%s" must be "ignore", "warn", "audit" or null.', Tag::class));

        $this->reboot('entity_invalid');
    }

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    protected static function createKernel(array $options = []): KernelInterface
    {
        /**
         * @var TestKernel $kernel
         */
        $kernel = parent::createKernel($options);
        $kernel->addTestBundle(DHAuditorBundle::class);
        $kernel->handleOptions($options);

        return $kernel;
    }

    /**
     * Boots the kernel with a configuration, then creates the entity and audit schemas, and a tag.
     */
    private function setUpSchemas(string $config): void
    {
        $this->reboot($config);
        $this->provider = $this->doctrineProvider();

        $entityManager = $this->entityManager();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropDatabase();
        $schemaTool->createSchema($entityManager->getMetadataFactory()->getAllMetadata());
        new SchemaManager($this->provider)->updateAuditSchema();

        $entityManager->persist(new Tag()->setTitle('tag'));
        $entityManager->flush();
        $entityManager->getConnection()->executeStatement('DELETE FROM tag_audit');
    }

    private function reboot(string $config): void
    {
        self::ensureKernelShutdown();
        self::bootKernel(['config' => static function (TestKernel $kernel) use ($config): void {
            $kernel->setClearCacheAfterShutdown(false);
            $kernel->addTestBundle(DoctrineBundle::class);
            $kernel->addTestBundle(SecurityBundle::class);
            $kernel->addTestBundle(TwigBundle::class);
            $kernel->addTestConfig(__DIR__.'/../Fixtures/Resources/config/direct_queries/'.$config.'.yaml');
            $kernel->addTestConfig(__DIR__.'/../Fixtures/Resources/config/doctrine.yaml');
            $kernel->addTestConfig(__DIR__.'/../Fixtures/Resources/config/security.yaml');
        }]);

        // the SQLite files of the fixture
        $directory = self::$kernel->getProjectDir().'/var';
        if (!is_dir($directory)) {
            mkdir($directory, 0o777, true);
        }
    }

    private function doctrineProvider(): DoctrineProvider
    {
        $provider = self::getContainer()->get(DoctrineProvider::class);
        $this->assertInstanceOf(DoctrineProvider::class, $provider);

        return $provider;
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }
}
