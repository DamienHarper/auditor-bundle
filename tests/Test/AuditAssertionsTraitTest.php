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
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use DH\AuditorBundle\Test\AuditAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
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

        $this->assertAuditCount(1, Post::class, $post->getId(), 'insert');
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

        $this->assertAuditCount(2, Post::class, $this->post()->getId(), 'insert');
    }

    public function testAFieldChangeIsAsserted(): void
    {
        $post = $this->post();
        $title = $post->getTitle();
        $updates = \count(self::getAuditEntries(Post::class, $post->getId(), 'update'));

        $post->setTitle('A new title');
        $this->flush();

        $this->assertAuditCount($updates + 1, Post::class, $post->getId(), 'update');
        $this->assertAuditFieldChanged(Post::class, (string) $post->getId(), 'title', $title, 'A new title');
    }

    public function testTheMostRecentChangeOfTheFieldIsAsserted(): void
    {
        $post = $this->post();
        $title = $post->getTitle();
        $post->setTitle('A new title');
        $this->flush();
        $post->setBody('A new body');
        $this->flush();

        $this->assertAuditFieldChanged(Post::class, (int) $post->getId(), 'title', $title, 'A new title');
    }

    public function testAWrongChangeFails(): void
    {
        $post = $this->post();
        $post->setTitle('A new title');
        $this->flush();

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('Last change of "title"');

        $this->assertAuditFieldChanged(Post::class, (string) $post->getId(), 'title', 'not the old title', 'A new title');
    }

    public function testAFieldThatNeverChangedFails(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('changed "unknown_field"');

        $this->assertAuditFieldChanged(Post::class, (string) $this->post()->getId(), 'unknown_field', null, 'x');
    }

    public function testACustomMessageIsUsed(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('my message');

        $this->assertAuditFieldChanged(Post::class, (string) $this->post()->getId(), 'unknown_field', null, 'x', 'my message');
    }

    public function testTheKeysOfArrayValuesAreComparedInAnyOrder(): void
    {
        $post = $this->post();
        $authors = array_filter($this->entityManager()->getRepository(Author::class)->findAll(), static fn (Author $author): bool => $author !== $post->getAuthor());
        $this->assertNotEmpty($authors);
        $post->setAuthor(reset($authors));
        $this->flush();

        $change = self::getAuditEntries(Post::class, $post->getId(), 'update')[0]->getDiffs()['author'] ?? null;
        $this->assertIsArray($change);
        $this->assertIsArray($change['new']);
        $this->assertGreaterThan(1, \count($change['new']));

        $reversed = static fn (mixed $value): mixed => \is_array($value) ? array_reverse($value, true) : $value;
        $this->assertAuditFieldChanged(Post::class, (int) $post->getId(), 'author', $reversed($change['old']), $reversed($change['new']));
    }

    public function testAssociationEntriesAreNotFieldChanges(): void
    {
        $post = $this->post();
        $tag = new Tag()->setTitle('A new tag');
        $this->entityManager()->persist($tag);
        $post->addTag($tag);
        $this->flush();

        $this->assertSame('associate', self::getAuditEntries(Post::class, $post->getId())[0]->type);
        $this->assertArrayHasKey('source', self::getAuditEntries(Post::class, $post->getId())[0]->getDiffs());

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('changed "source"');

        $this->assertAuditFieldChanged(Post::class, (int) $post->getId(), 'source', null, null);
    }

    public function testAChangeWithoutOldAndNewValuesFails(): void
    {
        $post = $this->post();
        // a legacy entry whose diff has no old value
        $this->provider->getStorageServiceForEntity(Post::class)->getEntityManager()->getConnection()->insert($this->auditTable(), [
            'schema_version' => 1,
            'type' => 'update',
            'object_id' => (string) $post->getId(),
            'diffs' => '{"title":{"new":"A new title"}}',
            'created_at' => '2999-01-01 00:00:00',
        ]);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('has no old and new values');

        $this->assertAuditFieldChanged(Post::class, (int) $post->getId(), 'title', null, 'A new title');
    }

    public function testAnEntityThatIsNotAuditedFails(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('"stdClass" is not audited');

        $this->assertAuditCount(0, \stdClass::class);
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
        $this->entityManager()->flush();
    }

    private function entityManager(): EntityManagerInterface
    {
        return $this->provider->getAuditingServiceForEntity(Post::class)->getEntityManager();
    }

    private function auditTable(): string
    {
        $reader = self::getContainer()->get(Reader::class);
        $this->assertInstanceOf(Reader::class, $reader);

        return $reader->getEntityAuditTableName(Post::class);
    }
}
