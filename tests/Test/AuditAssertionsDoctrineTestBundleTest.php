<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Test;

use DAMA\DoctrineTestBundle\Doctrine\DBAL\StaticDriver;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use DH\AuditorBundle\Test\AuditAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Small;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The assertions in a test wrapped in a transaction that is never committed, as DAMA DoctrineTestBundle does: the
 * test begins and rolls back the static transaction like the PHPUnit extension of DAMA, in the "assertions"
 * environment of the test application, which registers DAMADoctrineTestBundle.
 *
 * @internal
 */
#[Small]
final class AuditAssertionsDoctrineTestBundleTest extends KernelTestCase
{
    use AuditAssertionsTrait;
    use BlogSchemaSetupTrait;

    protected function setUp(): void
    {
        parent::setUp();
        StaticDriver::setKeepStaticConnections(true);
        StaticDriver::beginTransaction();
        self::bootKernel(['environment' => 'assertions']);

        $this->createAndInitDoctrineProvider();
        $this->configureEntities();
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();
        $this->setupEntities();
    }

    protected function tearDown(): void
    {
        // the static transaction rolls the schemas back
        StaticDriver::rollBack();
        StaticDriver::setKeepStaticConnections(false);

        parent::tearDown();
    }

    public function testTheEntriesOfAFlushAreSeenInsideTheTestTransaction(): void
    {
        $post = $this->entityManager()->getRepository(Post::class)->findOneBy([]);
        $this->assertInstanceOf(Post::class, $post);
        $title = $post->getTitle();

        $post->setTitle('A new title');
        $this->entityManager()->flush();

        $native = $this->entityManager()->getConnection()->getNativeConnection();
        $this->assertInstanceOf(\PDO::class, $native);
        $this->assertTrue($native->inTransaction(), 'The test runs in the static transaction of DAMA.');

        $this->assertAuditFieldChanged(Post::class, (int) $post->getId(), 'title', $title, 'A new title');
    }

    public function testTheEntriesOfATransactionOfTheApplicationAreSeen(): void
    {
        $post = $this->entityManager()->getRepository(Post::class)->findOneBy([]);
        $this->assertInstanceOf(Post::class, $post);
        $updates = \count(self::getAuditEntries(Post::class, $post->getId(), 'update'));

        $this->entityManager()->wrapInTransaction(static function (EntityManagerInterface $entityManager) use ($post): void {
            $post->setTitle('First');
            $entityManager->flush();
            $post->setTitle('Second');
            $entityManager->flush();
        });

        $this->assertAuditCount($updates + 2, Post::class, $post->getId(), 'update');
        $this->assertAuditFieldChanged(Post::class, (int) $post->getId(), 'title', 'First', 'Second');
    }

    private function createAndInitDoctrineProvider(): void
    {
        $provider = self::getContainer()->get(DoctrineProvider::class);
        $this->assertInstanceOf(DoctrineProvider::class, $provider);
        $this->provider = $provider;
    }

    private function entityManager(): EntityManagerInterface
    {
        return $this->provider->getAuditingServiceForEntity(Post::class)->getEntityManager();
    }
}
