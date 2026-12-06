<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Test;

use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use DH\AuditorBundle\Test\AuditAssertionsTrait;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Small;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[Small]
final class AuditAssertionsTraitTest extends KernelTestCase
{
    use AuditAssertionsTrait;
    use BlogSchemaSetupTrait;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();

        $this->createAndInitDoctrineProvider();
        $this->configureEntities();
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();
        $this->setupEntities();
    }

    public function testEntriesAreFilteredByObjectAndType(): void
    {
        $post = $this->post();
        $all = self::getAuditEntries(Post::class);

        $this->assertGreaterThan(\count(self::getAuditEntries(Post::class, $post->getId())), \count($all), 'Without $id, the entries of every post are read.');
        $this->assertGreaterThan(\count(self::getAuditEntries(Post::class, $post->getId(), 'insert')), \count(self::getAuditEntries(Post::class, $post->getId())), 'Without $type, the entries of every type are read.');
        foreach (self::getAuditEntries(Post::class, $post->getId(), 'insert') as $entry) {
            $this->assertSame((string) $post->getId(), $entry->objectId);
            $this->assertSame('insert', $entry->type);
        }

        self::assertAuditCount(1, Post::class, $post->getId(), 'insert');
    }

    public function testEntriesAreMostRecentFirst(): void
    {
        $post = $this->post();
        $post->setTitle('A new title');
        $this->flush();

        $entries = self::getAuditEntries(Post::class, $post->getId());

        $this->assertSame('update', $entries[0]->type);
        $title = $entries[0]->getDiffs()['title'] ?? null;
        $this->assertIsArray($title);
        $this->assertSame('A new title', $title['new'] ?? null);
        $this->assertSame('insert', $entries[\count($entries) - 1]->type);
    }

    public function testEntriesAreReadWithoutRolesNorReadScope(): void
    {
        $reader = self::getContainer()->get(Reader::class);
        $this->assertInstanceOf(Reader::class, $reader);
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);
        $configuration->setReadScope(static function (Query $query, string $entity): void {
            $query->addFilter(new SimpleFilter(Query::OBJECT_ID, 'out-of-scope'));
        });

        $this->assertNotEmpty(self::getAuditEntries(Post::class), 'The read scope is not applied.');
        $this->assertNotEmpty(self::getAuditEntries(Author::class), 'The roles of Author are not checked.');

        $this->expectException(AccessDeniedException::class);
        $reader->createQuery(Author::class);
    }

    public function testAWrongCountFails(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains(\sprintf('2 audit entries of "%s" #%s of type "insert".', Post::class, $this->post()->getId()));

        self::assertAuditCount(2, Post::class, $this->post()->getId(), 'insert');
    }

    public function testAFieldChangeIsAsserted(): void
    {
        $post = $this->post();
        $title = $post->getTitle();
        $updates = \count(self::getAuditEntries(Post::class, $post->getId(), 'update'));

        $post->setTitle('A new title');
        $this->flush();

        self::assertAuditCount($updates + 1, Post::class, $post->getId(), 'update');
        self::assertAuditFieldChanged(Post::class, (string) $post->getId(), 'title', $title, 'A new title');
    }

    public function testTheMostRecentChangeOfTheFieldIsAsserted(): void
    {
        $post = $this->post();
        $title = $post->getTitle();
        $post->setTitle('A new title');
        $this->flush();
        $post->setBody('A new body');
        $this->flush();

        self::assertAuditFieldChanged(Post::class, (int) $post->getId(), 'title', $title, 'A new title');
    }

    public function testAWrongChangeFails(): void
    {
        $post = $this->post();
        $post->setTitle('A new title');
        $this->flush();

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('Last change of "title"');

        self::assertAuditFieldChanged(Post::class, (string) $post->getId(), 'title', 'not the old title', 'A new title');
    }

    public function testAFieldThatNeverChangedFails(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('changed "unknown_field"');

        self::assertAuditFieldChanged(Post::class, (string) $this->post()->getId(), 'unknown_field', null, 'x');
    }

    public function testACustomMessageIsUsed(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('my message');

        self::assertAuditFieldChanged(Post::class, (string) $this->post()->getId(), 'unknown_field', null, 'x', 'my message');
    }

    private function createAndInitDoctrineProvider(): void
    {
        $provider = self::getContainer()->get(DoctrineProvider::class);
        $this->assertInstanceOf(DoctrineProvider::class, $provider);
        $this->provider = $provider;
    }

    private function post(): Post
    {
        $post = $this->provider->getAuditingServiceForEntity(Post::class)->getEntityManager()->getRepository(Post::class)->findOneBy([]);
        $this->assertInstanceOf(Post::class, $post);

        return $post;
    }

    private function flush(): void
    {
        $this->provider->getAuditingServiceForEntity(Post::class)->getEntityManager()->flush();
    }
}
