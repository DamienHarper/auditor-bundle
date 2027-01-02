<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Controller;

use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\RangeFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Revert\ConflictStrategy;
use DH\Auditor\Revert\Obstacle;
use DH\Auditor\Revert\ObstacleKind;
use DH\Auditor\Revert\Reference;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Traits\ReaderTrait;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use DH\AuditorBundle\History\HistoryPhraser;
use DH\AuditorBundle\Viewer\ActionReverts;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Small;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\AbstractBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * @internal
 */
#[Small]
final class RevertControllerTest extends WebTestCase
{
    use BlogSchemaSetupTrait;
    use ReaderTrait;

    private AbstractBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = self::createClient();
        $this->client->disableReboot();

        $this->createAndInitDoctrineProvider();
        $this->configureEntities();
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();
        $this->setupEntities();

        $entities = $this->provider->getConfiguration()->getEntities();
        $entities[Author::class]['roles']['view'] = ['ROLE_1'];
        $this->provider->getConfiguration()->setEntities($entities);
    }

    public function testAnActionIsRevertedOnceConfirmed(): void
    {
        $hash = $this->editPost('Edited');
        $this->login('ROLE_REVERT');

        $action = $this->client->request('GET', '/audit/transaction/'.$hash);
        $page = $this->client->click($action->filter('a[href$="/revert"]')->link());

        $this->assertResponseIsSuccessful();
        $this->assertSame('Edited', $this->titleOfThePost(), 'Nothing is written before the confirmation');
        $cells = $page->filter('tbody td')->each(static fn (Crawler $cell): string => $cell->text());
        $this->assertSame(['Change', 'Edited', 'title', '"Edited"', '"First post"'], [$cells[0], $cells[1], mb_strtolower($cells[2]), $cells[3], $cells[4]]);

        $this->client->submit($page->filter('form')->form());

        $this->assertResponseRedirects('/audit/transaction/'.$hash, 303);
        $this->assertSame('First post', $this->titleOfThePost());
        $this->assertSelectorTextContains('[role="status"]', 'The action was reverted.', '', $this->client->followRedirect());

        $entry = $this->latestEntryOfThePost();
        $this->assertSame('revert.user', $entry->username);
        $this->assertSame(['transactions' => [$hash]], $entry->via['data'] ?? null);
        $this->assertSame('main', $entry->userFirewall);

        $this->assertCount(0, $this->client->request('GET', '/audit/transaction/'.$hash)->filter('[role="status"]'), 'The message is shown once');
        $revert = $this->client->request('GET', '/audit/transaction/'.$entry->transactionId);
        $this->assertStringEndsWith('/audit/transaction/'.$hash, $revert->selectLink($hash)->link()->getUri(), 'The revert leads to the action');
        $page = $this->client->request('GET', '/audit/transaction/'.$hash.'/revert');
        $this->assertStringContainsString('There is nothing to revert', $page->text());
        $this->assertCount(0, $page->filter('button[type="submit"]'));
    }

    public function testTheRoleIsNeeded(): void
    {
        $hash = $this->editPost('Edited');
        $this->login();

        $this->assertCount(0, $this->client->request('GET', '/audit/transaction/'.$hash)->filter('a[href$="/revert"]'));

        $this->client->request('GET', '/audit/transaction/'.$hash.'/revert');
        $this->assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/audit/transaction/'.$hash.'/revert');
        $this->assertResponseStatusCodeSame(403);
    }

    public function testAnActionHiddenInPartIsNotReverted(): void
    {
        $post = $this->entityManager()->find(Post::class, 1);
        $author = $this->entityManager()->find(Author::class, 1);
        \assert($post instanceof Post && $author instanceof Author);
        $post->setTitle('Edited');
        $author->setFullname('Someone else');
        $this->entityManager()->flush();
        $hash = (string) $this->latestEntryOfThePost()->transactionId;

        $this->login('ROLE_REVERT');
        $this->assertCount(0, $this->client->request('GET', '/audit/transaction/'.$hash)->filter('a[href$="/revert"]'));
        $this->client->request('GET', '/audit/transaction/'.$hash.'/revert');
        $this->assertResponseStatusCodeSame(403);

        $this->login('ROLE_REVERT', 'ROLE_1');
        $this->assertCount(1, $this->client->request('GET', '/audit/transaction/'.$hash)->filter('a[href$="/revert"]'));
        $this->client->request('GET', '/audit/transaction/'.$hash.'/revert');
        $this->assertResponseIsSuccessful();
    }

    public function testAnActionHiddenInPartByTheReadScopeIsNotReverted(): void
    {
        $posts = $this->entityManager()->getRepository(Post::class)->findBy(['id' => [1, 2]]);
        foreach ($posts as $post) {
            $post->setTitle('Edited');
        }

        $this->entityManager()->flush();
        $hash = (string) $this->latestEntryOfThePost()->transactionId;
        $this->provider->getConfiguration()->setReadScope(static function (Query $query): void {
            $query->addFilter(new SimpleFilter(Query::OBJECT_ID, '1'));
        });
        $this->login('ROLE_REVERT');

        $this->assertCount(0, $this->client->request('GET', '/audit/transaction/'.$hash)->filter('a[href$="/revert"]'));
        $this->client->request('GET', '/audit/transaction/'.$hash.'/revert');
        $this->assertResponseStatusCodeSame(403);
    }

    public function testAnUnknownAction(): void
    {
        $this->login('ROLE_REVERT');

        $this->client->request('GET', '/audit/transaction/01JGMEXAMPLE0000000000000A/revert');
        $this->assertResponseStatusCodeSame(404);
    }

    public function testAnUnknownStrategy(): void
    {
        $this->login('ROLE_REVERT');

        $this->client->request('GET', '/audit/transaction/'.$this->editPost('Edited').'/revert?conflict=force');
        $this->assertResponseStatusCodeSame(400);
    }

    public function testTheTokenIsChecked(): void
    {
        $hash = $this->editPost('Edited');
        $this->login('ROLE_REVERT');
        $form = $this->client->request('GET', '/audit/transaction/'.$hash.'/revert')->filter('form')->form();
        $form['_token'] = 'forged';
        $this->client->submit($form);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame('Edited', $this->titleOfThePost());
    }

    public function testNothingIsWrittenWhenThePlanChanged(): void
    {
        $hash = $this->editPost('Edited');
        $this->login('ROLE_REVERT');
        $form = $this->client->request('GET', '/audit/transaction/'.$hash.'/revert?conflict=overwrite')->filter('form')->form();
        $this->editPost('Edited again');
        $page = $this->client->submit($form);

        $this->assertResponseStatusCodeSame(409);
        $this->assertSame('Edited again', $this->titleOfThePost());
        $this->assertStringContainsString('Nothing was written', $page->filter('[role="alert"]')->text());
        $this->assertStringContainsString('"Edited again"', $page->filter('tbody')->text());

        $this->client->submit($page->filter('form')->form());
        $this->assertResponseRedirects();
        $this->assertSame('First post', $this->titleOfThePost(), 'The new plan was confirmed');
    }

    public function testAConflictIsShownWithTheWaysToRevertAnyway(): void
    {
        $hash = $this->editPost('Edited');
        $this->editPost('Edited again');
        $this->login('ROLE_REVERT');
        $page = $this->client->request('GET', '/audit/transaction/'.$hash.'/revert');

        $this->assertStringContainsString('changed since this action.', $page->filter('section li')->text());
        $this->assertCount(0, $page->filter('button[type="submit"]'));
        $this->assertSame('Revert nothing', $page->filter('a[aria-current="true"]')->text());

        $page = $this->client->click($page->selectLink('Leave it as it is')->link());
        $this->assertStringContainsString('What is not put back', $page->text());
        $this->assertCount(0, $page->filter('button[type="submit"]'), 'The title was the only change');

        $page = $this->client->click($page->selectLink('Overwrite it')->link());
        $this->assertStringContainsString('What is overwritten', $page->text());
        $this->assertStringNotContainsString('What is not put back', $page->text());
        $this->client->submit($page->filter('form')->form());
        $this->assertResponseRedirects();
        $this->assertSame('First post', $this->titleOfThePost());
    }

    public function testAnObjectThatTheUserMayNotViewIsNotNamed(): void
    {
        $entities = $this->provider->getConfiguration()->getEntities();
        $entities[Author::class]['roles']['view'] = ['ROLE_REVERT'];
        $entities[Post::class]['roles']['view'] = ['ROLE_1'];
        $this->provider->getConfiguration()->setEntities($entities);

        $author = new Author();
        $author->setFullname('New author')->setEmail('new@example.com');
        $this->entityManager()->persist($author);
        $this->entityManager()->flush();
        $this->entityManager()->find(Post::class, 1)?->setCoauthor($author);
        $this->entityManager()->flush();
        $this->login('ROLE_REVERT');
        $hash = (string) $this->createReader()->createQuery(Author::class, ['type' => 'insert'])->execute()[0]->transactionId;

        $page = $this->client->request('GET', '/audit/transaction/'.$hash.'/revert');
        $this->assertResponseIsSuccessful();
        $this->assertSame('it refers to an object that would be deleted, or would be deleted with it.', $page->filter('section li')->text());

        // nor in the reason that comes from the database or from Doctrine
        $reverts = new ActionReverts($this->provider, self::createStub(AuthorizationCheckerInterface::class), self::getContainer()->get(HistoryPhraser::class), 'ROLE_REVERT');
        $refused = static fn (string $class): Obstacle => new Obstacle(ObstacleKind::Rejected, new Reference($class, '1'), $class.'#1: refused.');
        $this->assertSame([null, Author::class.'#1: refused.'], array_column($reverts->obstacles([$refused(Post::class), $refused(Author::class)], $this->createReader()), 'reason'));

        // the kind alone does not tell which object is not audited
        $notAudited = new Obstacle(ObstacleKind::NotAudited, new Reference(Author::class, '1'), 'Note#1, linked to it, is not audited.');
        $this->assertSame(['Note#1, linked to it, is not audited.'], array_column($reverts->obstacles([$notAudited], $this->createReader()), 'reason'));

        $this->login('ROLE_REVERT', 'ROLE_1');
        $page = $this->client->request('GET', '/audit/transaction/'.$hash.'/revert');
        $this->assertStringStartsWith('Post #1 · Coauthor —', $page->filter('section li')->text());
        $this->assertStringContainsString('/audit/DH-Auditor-Tests-Provider-Doctrine-Fixtures-Entity-Standard-Blog-Post/1', (string) $page->filter('section li a')->attr('href'));
    }

    public function testAnObjectThatTheReadScopeHidesIsNotNamed(): void
    {
        $reverts = new ActionReverts($this->provider, self::createStub(AuthorizationCheckerInterface::class), self::getContainer()->get(HistoryPhraser::class), 'ROLE_REVERT');
        $obstacle = static fn (string $id): Obstacle => new Obstacle(ObstacleKind::Rejected, new Reference(Post::class, $id), 'Post#'.$id.': refused.', 'title');
        $this->provider->getConfiguration()->setReadScope(static fn (Query $query): Query => $query->addFilter(new SimpleFilter(Query::OBJECT_ID, '1')));

        $rows = $reverts->obstacles([$obstacle('1'), $obstacle('2')], $this->createReader());

        $this->assertSame(['Post #1', 'title', 'Post#1: refused.'], [(string) $rows[0]['object'], $rows[0]['field'], $rows[0]['reason']]);
        $this->assertSame([null, null, null], [$rows[1]['object'], $rows[1]['field'], $rows[1]['reason']]);

        // nor is the reason that names no object
        $refused = new Obstacle(ObstacleKind::Rejected, null, 'The database refused the changes.');
        $this->assertSame([['kind' => 'rejected', 'object' => null, 'field' => null, 'reason' => null]], $reverts->obstacles([$refused], $this->createReader()));
        $this->provider->getConfiguration()->setReadScope(null);
        $this->assertSame([$refused->message], array_column($reverts->obstacles([$refused], $this->createReader()), 'reason'));
    }

    /**
     * The values of an object created again come from its whole history.
     */
    public function testTheValuesThatTheReadScopeHidesAreNotShown(): void
    {
        $this->editPost('Hidden');
        $hash = $this->editPost('Edited');
        $entry = $this->latestEntryOfThePost();
        $reverts = new ActionReverts($this->provider, self::createStub(AuthorizationCheckerInterface::class), self::getContainer()->get(HistoryPhraser::class), 'ROLE_REVERT');
        $refused = new Obstacle(ObstacleKind::Rejected, new Reference(Post::class, '1'), 'Post#1: "Hidden" is refused.');
        $read = fn (): array => [
            \array_map(static fn (array $change): array => [$change['old'], $change['new']], $reverts->operations($reverts->plan($hash, ConflictStrategy::Refuse), $this->createReader())[0]['changes']),
            $reverts->obstacles([$refused], $this->createReader())[0]['reason'],
        ];
        $shown = [[['"Edited"', '"Hidden"']], $refused->message];
        $this->assertSame($shown, $read());

        foreach ([[0, $shown], [$entry->id, [[['***', '***']], null]]] as [$from, $expected]) {
            $this->provider->getConfiguration()->setReadScope(static fn (Query $query): Query => $query->addFilter(new RangeFilter(Query::ID, $from)));
            $this->assertSame($expected, $read());
        }
    }

    public function testTheRevertIsNotFoundWhileAuditorIsDisabled(): void
    {
        $hash = $this->editPost('Edited');
        $this->login('ROLE_REVERT');
        $this->provider->getAuditor()->getConfiguration()->disable();

        $this->client->request('GET', '/audit/transaction/'.$hash.'/revert');
        $this->assertResponseStatusCodeSame(404);
    }

    private function createAndInitDoctrineProvider(): void
    {
        $this->provider = self::getContainer()->get(DoctrineProvider::class);
    }

    private function createReader(): Reader
    {
        return new Reader($this->provider);
    }

    private function entityManager(): EntityManagerInterface
    {
        return $this->provider->getAuditingServiceForEntity(Post::class)->getEntityManager();
    }

    private function editPost(string $title): string
    {
        $this->entityManager()->clear();
        $post = $this->entityManager()->find(Post::class, 1);
        $this->assertInstanceOf(Post::class, $post);
        $post->setTitle($title);
        $this->entityManager()->flush();

        return (string) $this->latestEntryOfThePost()->transactionId;
    }

    private function latestEntryOfThePost(): Entry
    {
        return $this->createReader()->createQuery(Post::class)->execute()[0];
    }

    private function titleOfThePost(): ?string
    {
        $this->entityManager()->clear();

        return $this->entityManager()->find(Post::class, 1)?->getTitle();
    }

    /**
     * The users of tests/App/config/packages/security.yaml.
     */
    private function login(string ...$roles): void
    {
        $username = [] === $roles ? 'dark.vador' : (\in_array('ROLE_1', $roles, true) ? 'revert.role1' : 'revert.user');
        $this->client->loginUser(new InMemoryUser($username, '$argon2id$v=19$m=65536,t=4,p=1$g1yZVCS0GJ32k2fFqBBtqw$359jLODXkhqVWtD/rf+CjiNz9r/kIvhJlenPBnW851Y', [] === $roles ? ['ROLE_USER'] : array_values($roles)));
    }
}
