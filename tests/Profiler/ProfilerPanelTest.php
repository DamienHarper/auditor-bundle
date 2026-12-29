<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Profiler;

use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\AuditorBundle\Profiler\AuditorDataCollector;
use DH\AuditorBundle\Profiler\ChangeRecorder;
use DH\AuditorBundle\Tests\Fixtures\Profiler\Main\Draft;
use DH\AuditorBundle\Tests\Fixtures\Profiler\Other\Invoice;
use PHPUnit\Framework\Attributes\Small;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpKernel\Profiler\Profile;

/**
 * @internal
 */
#[Small]
final class ProfilerPanelTest extends ProfilerTestCase
{
    public function testPanel(): void
    {
        $post = $this->persistPost();
        $this->entityManager->persist(new Draft('A draft'));
        $this->entityManager->flush();
        $this->entityManager->getConnection()->executeStatement("UPDATE post SET title = 'x'");
        $this->otherEntityManager->persist(new Invoice('I1'));
        $this->otherEntityManager->flush();

        $crawler = $this->profile('panel=dh_auditor');

        $this->assertSame(['1', '2', '1'], $crawler->filter('.metric .value')->each(static fn (Crawler $node): string => $node->text()));
        $tables = $crawler->filter('#collector-content table');
        $this->assertCount(3, $tables);
        $this->assertStringContainsString('Invoice', $tables->eq(0)->filter('tbody tr.status-warning')->text());
        $this->assertStringContainsString('the auditor does not listen to its entity manager', $tables->eq(0)->text());
        $this->assertStringContainsString('Draft', $tables->eq(0)->filter('tbody tr')->eq(1)->text());
        $this->assertStringContainsString("UPDATE post SET title = 'x'", $tables->eq(1)->text());
        $this->assertStringContainsString('Post #'.$post->getId(), $tables->eq(2)->text());
        $this->assertStringContainsString('title, created_at', $tables->eq(2)->text());
        $this->assertStringContainsString('body: the field has an #[Ignore] attribute', $tables->eq(2)->text());
        $this->assertSame('2', $crawler->filter('#menu-profiler .selected .count')->text());
    }

    public function testNothingToSuspect(): void
    {
        $this->persistPost();
        $this->entityManager->flush();

        $crawler = $this->profile('panel=dh_auditor');

        $this->assertCount(1, $crawler->filter('#collector-content table'));
        $this->assertCount(0, $crawler->filter('#menu-profiler .selected .count'));
        $this->assertCount(0, $crawler->filter('#collector-content .status-warning'));
    }

    public function testNoChange(): void
    {
        $crawler = $this->profile('panel=dh_auditor');

        $this->assertCount(0, $crawler->filter('#collector-content table'));
        $this->assertStringContainsString('audit:doctor', $crawler->filter('#collector-content .empty')->text());
    }

    public function testFailureAndTruncation(): void
    {
        $recorder = self::getContainer()->get(ChangeRecorder::class);
        $this->assertInstanceOf(ChangeRecorder::class, $recorder);
        for ($i = 0; $i <= ChangeRecorder::MAX_RECORDS; ++$i) {
            $recorder->recordStatement('default', 'DELETE FROM draft WHERE id = '.$i);
        }

        $configuration = $this->provider()->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);
        $configuration->setIgnoredColumnsResolver(static fn (Post $post): array => null === $post->getId() ? throw new \LogicException('No identifier yet.') : []);
        $this->persistPost();
        $this->entityManager->flush();

        $crawler = $this->profile('panel=dh_auditor');

        $this->assertStringContainsString('No identifier yet.', $crawler->filter('#collector-content .card')->eq(0)->text());
        $this->assertStringContainsString('too many changes', $crawler->filter('#collector-content .card')->eq(1)->text());
    }

    public function testToolbar(): void
    {
        $this->persistPost();
        $this->entityManager->flush();
        $this->entityManager->getConnection()->executeStatement("UPDATE post SET title = 'x'");

        $block = $this->toolbar()->filter('.sf-toolbar-block-dh_auditor');

        $this->assertCount(1, $block);
        $this->assertStringContainsString('sf-toolbar-status-yellow', (string) $block->attr('class'));
        $this->assertSame('1', $block->filter('.sf-toolbar-value')->text());
    }

    public function testToolbarWithoutChange(): void
    {
        $this->assertCount(0, $this->toolbar()->filter('.sf-toolbar-block-dh_auditor'));
    }

    private function profile(string $query): Crawler
    {
        [$client, $token] = $this->request();
        $crawler = $client->request('GET', '/_profiler/'.$token.'?'.$query);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function toolbar(): Crawler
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
    private function request(): array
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
}
