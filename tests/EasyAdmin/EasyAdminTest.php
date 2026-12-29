<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\EasyAdmin;

use DH\Auditor\Auditor;
use DH\Auditor\Blame\BlameContext;
use DH\Auditor\History\HistoryItem;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointKind;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Provider\Doctrine\Persistence\Schema\SchemaManager;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Comment;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use DH\Auditor\User\User;
use DH\AuditorBundle\EasyAdmin\HistoryActionFactory;
use DH\AuditorBundle\EasyAdmin\HistoryField;
use DH\AuditorBundle\History\Phrase;
use DH\AuditorBundle\Tests\App\Logger\MemoryLogger;
use DH\AuditorBundle\Twig\ViewableEntityExtension;
use DH\AuditorBundle\Viewer\AuditViewerUrlGenerator;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\AbstractBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * Runs in the "easyadmin" environment of the test application: the viewer in an EasyAdmin dashboard
 * (viewer.easyadmin_dashboard), the history field and the history action of its CRUD controllers.
 *
 * @internal
 */
#[Small]
final class EasyAdminTest extends WebTestCase
{
    use BlogSchemaSetupTrait;

    private const string POST_URL = '/audit/DH-Auditor-Tests-Provider-Doctrine-Fixtures-Entity-Standard-Blog-Post';

    private const string TAG_URL = '/audit/DH-Auditor-Tests-Provider-Doctrine-Fixtures-Entity-Standard-Blog-Tag';

    private AbstractBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = self::createClient(['environment' => 'easyadmin']);
        $this->client->disableReboot();

        $this->createAndInitDoctrineProvider();
        $this->configureEntities();
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();
        $this->setupEntities();
        $this->login('dark.vador', 'ROLE_USER');
    }

    public function testTheViewerPagesAreShownInTheDashboard(): void
    {
        $id = $this->post()->getId();
        foreach (['/audit', self::POST_URL, self::POST_URL.'/'.$id, self::POST_URL.'/'.$id.'/revisions'] as $url) {
            $crawler = $this->client->request('GET', $url);

            $this->assertResponseIsSuccessful($url);
            $this->assertCount(1, $crawler->filter('body.ea [data-dh-auditor-easyadmin] > [data-dh-auditor-viewer]'), $url);
            $this->assertCount(1, $crawler->filter('h1'), $url.': one heading, the one of the page');
            $this->assertStringContainsString('auditor', $crawler->filter('title')->text(), $url);
            $this->assertCount(1, $crawler->filter('link[href*="bundles/dhauditor/app"]'), $url);
            $this->assertCount(0, $crawler->filter('link[href*="bundles/dhauditor/preflight"]'), $url.': the page of EasyAdmin is not reset');
            $this->assertCount(1, $crawler->filter('head script[src*="bundles/dhauditor/viewer"][data-dh-auditor-theme="host"]'), $url.': EasyAdmin sets the color scheme');
            $this->assertCount(0, $crawler->filter('[data-dh-auditor-theme-toggle]'), $url);
            $this->assertStringContainsString('Audit log', $crawler->filter('#main-menu')->text(), $url.': the menu of the dashboard');
        }
    }

    public function testTheMenuItemOfTheViewerIsSelectedOnAllItsPages(): void
    {
        foreach (['/audit', self::POST_URL, self::POST_URL.'/'.$this->post()->getId()] as $url) {
            $this->assertSame(['/audit'], $this->selectedMenuItems($url), $url);
            $this->assertCount(1, $this->client->getCrawler()->filter('#main-menu .is-expanded'), $url.': its submenu is open');
        }
    }

    public function testTheMenuItemOfThePageItselfIsSelectedFirst(): void
    {
        $this->assertSame([self::TAG_URL], $this->selectedMenuItems(self::TAG_URL));
        $this->assertCount(0, $this->client->getCrawler()->filter('#main-menu .is-expanded'));
    }

    public function testTheLanguageMenuKeepsThePage(): void
    {
        // the viewer imported with a locale in its path (/admin/{_locale})
        self::getContainer()->get('event_dispatcher')->addListener(KernelEvents::REQUEST, static function (RequestEvent $event): void {
            $event->getRequest()->attributes->set('_route_params', $event->getRequest()->attributes->get('_route_params') + ['_locale' => 'en']);
        }, 16);
        $crawler = $this->client->request('GET', self::POST_URL.'?type=insert');

        // the menu is in the header of the page and in the one of the small screens
        $this->assertCount(2, $crawler->filter('.dropdown-settings a[href="'.self::POST_URL.'?type=insert&_locale=fr"]'));
        $this->assertCount(0, $crawler->filter('.dropdown-settings a[href*="/admin"]'));
    }

    public function testTheLanguageMenuLeadsToTheDashboardWithoutLocaleInTheUrl(): void
    {
        $crawler = $this->client->request('GET', self::POST_URL);

        $this->assertCount(2, $crawler->filter('.dropdown-settings a[href*="/admin?_locale=fr"]'));
    }

    public function testAPageForwardedByEasyAdminWithoutTheDashboardKeepsItsOwnLayout(): void
    {
        $request = Request::create('/admin?routeName=dh_auditor_list_audits');
        $request->attributes->set('_route', 'admin');
        $request->attributes->set('easyadmin_context', new \stdClass());
        self::getContainer()->get('request_stack')->push($request);

        $html = self::getContainer()->get('twig')->render('@DHAuditor/layout.html.twig');

        $this->assertStringNotContainsString('data-dh-auditor-easyadmin', $html);
        $this->assertStringContainsString('data-dh-auditor-theme-toggle', $html);
    }

    /**
     * EasyAdmin runs the controller of ?routeName=… in place of the one of the URL.
     */
    public function testAForwardedExportIsLoggedAsAnExport(): void
    {
        foreach (['/audit', '/admin'] as $url) {
            $context = $this->accessLogContext($url.'?routeName=dh_auditor_export&format=csv');

            $this->assertResponseIsSuccessful($url);
            $this->assertSame('dh_auditor_export', $context['route'] ?? null, $url);
            $this->assertSame([], $context['route_params'], $url);
            $this->assertSame(['format' => 'csv'], $context['query'], $url);
        }

        $context = $this->accessLogContext('/audit?routeName=unknown_route');
        $this->assertSame('dh_auditor_list_audits', $context['route'] ?? null, 'the name of a route that does not exist is not logged');
    }

    public function testAForwardedExportDeniedByAnAccessControlRuleIsLogged(): void
    {
        $context = $this->accessLogContext('/admin?routeName=dh_auditor_export&format=csv', ['REMOTE_ADDR' => '10.9.9.9']);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame('dh_auditor_export', $context['route']);
        $this->assertSame(403, $context['status']);
    }

    public function testAnOlderActionsFragmentHasNoLayout(): void
    {
        $this->client->request('GET', self::POST_URL.'/'.$this->post()->getId(), server: ['HTTP_X_DH_AUDITOR_FRAGMENT' => '1']);

        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('<html', (string) $this->client->getResponse()->getContent());
    }

    public function testTheExportIsNotADashboardPage(): void
    {
        $router = self::getContainer()->get('router');

        $this->assertArrayNotHasKey('dashboardControllerFqcn', $router->getRouteCollection()->get('dh_auditor_export')->getDefaults());
        $this->assertArrayHasKey('dashboardControllerFqcn', $router->getRouteCollection()->get('dh_auditor_list_audits')->getDefaults());
    }

    public function testTheHistoryFieldShowsTheHistoryOfTheEntity(): void
    {
        $crawler = $this->client->request('GET', '/admin/post/'.$this->post()->getId());

        $this->assertResponseIsSuccessful();
        $history = $crawler->filter('.field-dh-auditor-history [data-dh-auditor-history]');
        $this->assertCount(1, $history);
        $this->assertCount(1, $history->filter('[data-dh-auditor-action]'), 'the limit of the field');
        $this->assertCount(1, $history->filter('details'), 'the details are shown');
        $this->assertCount(0, $crawler->filter('.field-dh-auditor-history .field-label'), 'the component has its own title');
        $this->assertCount(1, $crawler->filter('link[href*="bundles/dhauditor/app"]'));
    }

    public function testTheTimelineOptionFollowsTheComponentsOfEasyAdmin(): void
    {
        $hasTimeline = self::getContainer()->get('twig')->getLoader()->exists('@EasyAdmin/components/Timeline/Item.html.twig');

        $this->assertSame($hasTimeline, HistoryField::new()->getAsDto()->getCustomOption(HistoryField::OPTION_TIMELINE));
    }

    public function testTheHistoryFieldIsATimeline(): void
    {
        $this->requireTimeline();

        $crawler = $this->client->request('GET', '/admin/post/'.$this->post()->getId());

        $items = $crawler->filter('.field-dh-auditor-history [data-dh-auditor-history] > ol.ea-timeline > li.ea-timeline-item');
        $this->assertCount(1, $items);
        $this->assertNotNull($items->attr('data-dh-auditor-action'));
        $this->assertCount(1, $items->filter('time.ea-timeline-time[datetime]'));
        $this->assertCount(1, $items->filter('.ea-timeline-content details[data-dh-auditor-details] table'));
        $this->assertCount(1, $crawler->filter('.field-dh-auditor-history [data-dh-auditor-older]'), 'the older actions are one link away');
    }

    public function testAnItemOfTheTimelineTellsWhoDidWhatAndHow(): void
    {
        $this->requireTimeline();
        $this->editThePostAsAnImpersonatedUser();

        $item = $this->renderField(HistoryField::new())->filter('li.ea-timeline-item')->first();

        $this->assertSame('jane retitled the post', $item->filter('.ea-timeline-title')->text());
        $this->assertStringContainsString('ea-timeline-item-info', (string) $item->attr('class'));
        $badges = $item->filter('.ea-timeline-content .badge')->each(static fn (Crawler $badge): string => $badge->text());
        $this->assertCount(3, $badges);
        $this->assertSame('via import · Batch #42', $badges[1]);
        $this->assertStringContainsString('admin', $badges[2]);
        $this->assertSame('{"file":"posts.csv"}', $item->filter('.badge')->eq(1)->attr('title'));
        $this->assertCount(0, $item->filter('details'), 'the details are off by default');
        $this->assertCount(1, $item->filter('.ea-timeline-content a[href*="/transaction/"][href*="root="]'), 'the action opens in the viewer');
    }

    public function testAnItemOfTheTimelineTellsTheToolOfAnAgent(): void
    {
        $this->requireTimeline();
        $entry = Entry::fromArray([
            'type' => 'update',
            'transaction_id' => 'agent-1',
            'created_at' => new \DateTimeImmutable(),
            'blame' => json_encode(['username' => 'julie', 'via' => BlameContext::agent('support', 'refund_order')->toArray()], JSON_THROW_ON_ERROR),
        ]);
        $row = ['item' => new HistoryItem('agent-1', [$entry]), 'phrase' => new Phrase([], null), 'context' => null, 'sealed' => null];

        $html = self::getContainer()->get('twig')->render('@DHAuditor/EasyAdmin/_timeline.html.twig', ['rows' => [['row' => $row]], 'root' => 'App\Post:1', 'details' => false]);

        $this->assertSame('via agent · support · refund_order', new Crawler($html)->filter('.badge')->eq(1)->text());
    }

    #[TestWith(['created', 'success'])]
    #[TestWith(['added', 'info'])]
    #[TestWith(['removed', 'info'])]
    #[TestWith(['deleted', 'danger'])]
    #[TestWith(['edited', 'info'])]
    #[TestWith(['status', 'info'])]
    #[TestWith(['toggle', 'info'])]
    #[TestWith(['text', 'info'])]
    #[TestWith(['json', 'info'])]
    #[TestWith(['snapshot', null])]
    #[TestWith(['icon of a describer', 'info'])]
    #[TestWith([null, 'info'])]
    public function testTheMarkerOfAnItemTellsTheKindOfChange(?string $icon, ?string $color): void
    {
        $this->requireTimeline();
        $entry = new Reader($this->provider)->createQuery(Post::class)->execute()[0];
        $this->assertInstanceOf(Entry::class, $entry);
        $row = ['item' => new HistoryItem((string) $entry->transactionId, [$entry]), 'phrase' => new Phrase([], $icon), 'context' => null, 'sealed' => null];

        $html = self::getContainer()->get('twig')->render('@DHAuditor/EasyAdmin/_timeline.html.twig', ['rows' => [['row' => $row, 'element' => null]], 'root' => null, 'details' => false]);

        $item = new Crawler($html)->filter('li');
        $this->assertSame('ea-timeline-item'.(null === $color ? '' : ' ea-timeline-item-'.$color), $item->attr('class'));
        $this->assertCount(1, $item->filter('.ea-timeline-marker-icon svg'));
    }

    /**
     * The styles of the bundle are loaded after the ones of EasyAdmin, in later cascade layers: their reset would remove
     * the paddings of the timeline. The technical details inside keep the reset.
     */
    public function testTheResetOfTheBundleLeavesTheTimelineOut(): void
    {
        $css = (string) file_get_contents(__DIR__.'/../../src/Resources/public/app.css');

        $this->assertSame(mb_substr_count($css, '[data-dh-auditor-element] *'), mb_substr_count($css, '[data-dh-auditor-timeline] :not([data-dh-auditor-details],[data-dh-auditor-details] *)'));
        $this->assertStringContainsString('data-dh-auditor-timeline', $css);
    }

    /**
     * EasyAdmin 5.0 to 5.11 has no Timeline component.
     */
    public function testTheHistoryFieldShowsTheRowsOfTheViewerWithoutTheTimeline(): void
    {
        $crawler = $this->renderField(HistoryField::new()->setCustomOption(HistoryField::OPTION_TIMELINE, false));

        $this->assertCount(0, $crawler->filter('.ea-timeline'));
        $this->assertGreaterThan(1, $crawler->filter('[data-dh-auditor-history] > ol > li[data-dh-auditor-action]')->count());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testTheHistoryFieldMarksTheSealedActions(bool $timeline): void
    {
        if ($timeline) {
            $this->requireTimeline();
        }

        $this->sealTheAuditsOfThePost();
        $this->editThePostAsAnImpersonatedUser();

        $crawler = $this->renderField(HistoryField::new()->showAttached(false)->setCustomOption(HistoryField::OPTION_TIMELINE, $timeline));

        $sealed = $crawler->filter('li[data-dh-auditor-action]')->each(static fn (Crawler $item): int => $item->filter('[data-dh-auditor-sealed]')->count());
        $this->assertGreaterThan(1, \count($sealed));
        $this->assertSame([0, ...array_fill(0, \count($sealed) - 1, 1)], $sealed, 'the last action was written after the seal');
    }

    public function testTheHistoryComponentMarksTheSealedActionsOnDemand(): void
    {
        $this->sealTheAuditsOfThePost();
        $marks = fn (array $options): int => new Crawler(self::getContainer()->get('twig')->createTemplate('{{ component("DhAuditor:History", options) }}')->render(['options' => ['subject' => $this->post(), 'attached' => false] + $options]))->filter('[data-dh-auditor-sealed]')->count();

        $this->assertSame(0, $marks([]));
        $this->assertGreaterThan(0, $marks(['sealed' => true]));
    }

    public function testTheHistoryFieldIsOnTheDetailPageOnly(): void
    {
        $this->assertCount(0, $this->client->request('GET', '/admin/post')->filter('[data-dh-auditor-history]'));
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $this->client->request('GET', '/admin/post/'.$this->post()->getId().'/edit')->filter('[data-dh-auditor-history]'));
        $this->assertResponseIsSuccessful();
    }

    public function testTheHistoryFieldShowsNoActionToAUserWhoMayNotViewTheAudits(): void
    {
        $author = $this->provider->getStorageServiceForEntity(Author::class)->getEntityManager()->getRepository(Author::class)->findOneBy([]);
        $this->assertInstanceOf(Author::class, $author);

        $crawler = $this->client->request('GET', '/admin/author/'.$author->getId());

        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('[data-dh-auditor-history]'));
        $this->assertCount(0, $crawler->filter('[data-dh-auditor-action]'));
    }

    public function testTheHistoryFieldRefusesAnInvalidLimit(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        HistoryField::new()->setLimit(0);
    }

    public function testTheHistoryFieldLeavesOutTheAttachedEntitiesOnDemand(): void
    {
        $this->assertTrue(HistoryField::new()->getAsDto()->getCustomOption(HistoryField::OPTION_ATTACHED));
        $this->assertFalse(HistoryField::new()->showAttached(false)->getAsDto()->getCustomOption(HistoryField::OPTION_ATTACHED));
    }

    public function testTheHistoryActionOpensTheHistoryOfTheEntity(): void
    {
        $crawler = $this->client->request('GET', '/admin/post');

        $this->assertResponseIsSuccessful();
        $id = $this->post()->getId();
        $link = $crawler->filter('tr[data-id="'.$id.'"] a[data-action-name="'.HistoryActionFactory::NAME.'"]');
        $this->assertSame(self::POST_URL.'/'.$id, $link->attr('href'));
        $this->assertSame('Activity', mb_trim($link->text()));
    }

    public function testTheHistoryActionIsHiddenFromAUserWhoMayNotViewTheAudits(): void
    {
        $url = '/admin/author';
        $selector = 'a[data-action-name="'.HistoryActionFactory::NAME.'"]';
        $this->assertCount(0, $this->client->request('GET', $url)->filter($selector));
        $this->assertResponseIsSuccessful();

        $this->login('role1.user', 'ROLE_1');
        $this->assertGreaterThan(0, $this->client->request('GET', $url)->filter($selector)->count());
    }

    public function testTheHistoryActionIsHiddenWhenTheViewerCannotShowTheHistory(): void
    {
        self::getContainer()->get(Auditor::class)->getConfiguration()->disable();

        $crawler = $this->client->request('GET', '/admin/post');

        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('a[data-action-name="'.HistoryActionFactory::NAME.'"]'));
    }

    public function testTheHistoryActionIsHiddenForAnEntityWithoutAuditTable(): void
    {
        $factory = static fn (bool $enabled): HistoryActionFactory => new HistoryActionFactory(
            self::getContainer()->get(AuditViewerUrlGenerator::class),
            self::getContainer()->get(ViewableEntityExtension::class),
            new DoctrineProvider(new Configuration(['skip_disabled_entities' => true, 'entities' => [Post::class => ['enabled' => $enabled]]])),
        );

        $metadata = $this->provider->getStorageServiceForEntity(Post::class)->getEntityManager()->getClassMetadata(Post::class);
        $post = new EntityDto(Post::class, $metadata, null, $this->post());

        $this->assertTrue($factory(true)->create()->getAsDto()->isDisplayed($post));
        $this->assertFalse($factory(false)->create()->getAsDto()->isDisplayed($post));
    }

    private function requireTimeline(): void
    {
        if (true !== HistoryField::new()->getAsDto()->getCustomOption(HistoryField::OPTION_TIMELINE)) {
            $this->markTestSkipped('EasyAdmin 5.12 or later is needed.');
        }
    }

    /**
     * The field as the detail page of EasyAdmin renders it.
     */
    private function renderField(HistoryField $field): Crawler
    {
        return new Crawler(self::getContainer()->get('twig')->render('@DHAuditor/EasyAdmin/history_field.html.twig', [
            'field' => $field->getAsDto(),
            'entity' => ['instance' => $this->post()],
        ]));
    }

    private function editThePostAsAnImpersonatedUser(): void
    {
        $entityManager = $this->provider->getStorageServiceForEntity(Post::class)->getEntityManager();
        $user = new User('7', 'jane', User::class, new User('1', 'admin', User::class));
        $this->provider->getAuditor()->getConfiguration()->getBlameContextStack()->run(new BlameContext('import', 'Batch #42', ['file' => 'posts.csv'], $user), function () use ($entityManager): void {
            $this->post()->setTitle('New title');
            $entityManager->flush();
        });
    }

    /**
     * A seal of the entries written so far, as IntegrityManager::seal() writes it, without key.
     */
    private function sealTheAuditsOfThePost(): void
    {
        $table = new SchemaManager($this->provider)->resolveAuditTableName(Post::class, $this->provider->getConfiguration());
        $this->assertIsString($table);
        $manager = new IntegrityManager($this->provider);
        $manager->recordVerification($manager->verify($table));

        $connection = $this->provider->getStorageServiceForEntity(Post::class)->getEntityManager()->getConnection();
        $last = $connection->fetchAssociative('SELECT id, hash FROM '.$table.' ORDER BY id DESC LIMIT 1');
        $this->assertIsArray($last);
        $connection->insert($this->provider->getConfiguration()->getCheckpointTableName(), new Checkpoint($table, CheckpointKind::Seal, (int) $last['id'], (string) $last['hash'], null, new \DateTimeImmutable())->toRow());
    }

    /**
     * @return list<string> the URLs of the selected items
     */
    private function selectedMenuItems(string $url): array
    {
        return $this->client->request('GET', $url)->filter('#main-menu .is-active > a')->each(static fn (Crawler $link): string => (string) $link->attr('href'));
    }

    /**
     * @param array<string, string> $server
     *
     * @return array<mixed>
     */
    private function accessLogContext(string $url, array $server = []): array
    {
        $logger = self::getContainer()->get('logger');
        $this->assertInstanceOf(MemoryLogger::class, $logger);
        $logger->reset();

        // the export is streamed
        ob_start();
        $this->client->request('GET', $url, server: $server);
        ob_end_clean();

        $records = $logger->records('Audit viewer request: {route}');
        $this->assertCount(1, $records, $url);

        return $records[0]['context'];
    }

    /**
     * The user as security.yaml declares them: with another password or role, the firewall would log them out.
     */
    private function login(string $username, string $role): void
    {
        $this->client->loginUser(new InMemoryUser($username, '$argon2id$v=19$m=65536,t=4,p=1$g1yZVCS0GJ32k2fFqBBtqw$359jLODXkhqVWtD/rf+CjiNz9r/kIvhJlenPBnW851Y', [$role]));
    }

    private function post(): Post
    {
        $post = $this->provider->getStorageServiceForEntity(Post::class)->getEntityManager()->getRepository(Post::class)->findOneBy([]);
        $this->assertInstanceOf(Post::class, $post);

        return $post;
    }

    private function createAndInitDoctrineProvider(): void
    {
        $provider = self::getContainer()->get(DoctrineProvider::class);
        $this->assertInstanceOf(DoctrineProvider::class, $provider);
        $this->provider = $provider;
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true, 'roles' => ['view' => ['ROLE_1']]],
            Post::class => ['enabled' => true, 'integrity' => true],
            Comment::class => ['enabled' => true],
            Tag::class => ['enabled' => true],
        ]);
    }
}
