<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Viewer;

use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Traits\ReaderTrait;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use DH\AuditorBundle\Viewer\ActivityGraphProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;

/**
 * @internal
 */
#[Small]
#[CoversClass(ActivityGraphProvider::class)]
final class ActivityGraphProviderTest extends WebTestCase
{
    use BlogSchemaSetupTrait;
    use ReaderTrait;

    protected function setUp(): void
    {
        parent::setUp();
        self::createClient();
        // provider with 1 em for both storage and auditing
        $this->createAndInitDoctrineProvider();
        // declare audited entities
        $this->configureEntities();
        // setup entity and audit schemas
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();
    }

    #[Test]
    public function testReturnsArrayWithCorrectLength(): void
    {
        $provider = new ActivityGraphProvider(7, 'bottom', false, 300);
        $reader = $this->createReader();

        $result = $provider->getActivityData(Post::class, $reader);

        $this->assertCount(7, $result);
    }

    #[Test]
    public function testReturnsZerosWhenNoActivity(): void
    {
        $provider = new ActivityGraphProvider(7, 'bottom', false, 300);
        $reader = $this->createReader();

        $result = $provider->getActivityData(Post::class, $reader);

        // Fresh database should have no activity
        $this->assertSame([0, 0, 0, 0, 0, 0, 0], $result);
    }

    #[Test]
    public function testReturnsCachedDataWhenAvailable(): void
    {
        $provider = new ActivityGraphProvider(7, 'bottom', true, 300, new ArrayAdapter());
        $reader = $this->createReader();
        $data = $provider->getActivityDataWithRaw(Post::class, $reader);

        $entityManager = $this->provider->getAuditingServiceForEntity(Post::class)->getEntityManager();
        $entityManager->persist(new Post()->setTitle('Another')->setBody('…')->setCreatedAt(new \DateTimeImmutable()));
        $entityManager->flush();

        $this->assertSame($data, $provider->getActivityDataWithRaw(Post::class, $reader));
        $this->assertSame(array_sum($data['raw']) + 1, array_sum(new ActivityGraphProvider(7, 'bottom', false, 300)->getActivityDataWithRaw(Post::class, $reader)['raw']));
    }

    #[Test]
    public function testStoresInCacheOnMiss(): void
    {
        $value = $this->createMock(CacheItemInterface::class);
        $value->method('isHit')->willReturn(false);
        $value->expects($this->once())->method('set');
        $value->expects($this->once())->method('expiresAfter')->with(300);

        $generation = $this->createMock(CacheItemInterface::class);
        $generation->method('isHit')->willReturn(false);
        $generation->expects($this->once())->method('set');
        $generation->method('getKey')->willReturn('dh_auditor.generation.v1.post');
        // whatever the default lifetime of the pool
        $generation->expects($this->once())->method('expiresAfter')->with($this->greaterThan(86_400 * 365));

        $cache = $this->createMock(CacheItemPoolInterface::class);
        $cache->method('getItem')->willReturn($value);
        $cache->expects($this->once())->method('getItems')->willReturn([$generation]);
        $cache->expects($this->exactly(2))->method('save');

        $provider = new ActivityGraphProvider(7, 'bottom', true, 300, $cache);
        $reader = $this->createReader();

        $provider->getActivityData(Post::class, $reader);
    }

    #[Test]
    public function testAppliesTagsWithTagAwareCache(): void
    {
        // This test verifies that when a TagAwareAdapterInterface is used,
        // the provider correctly identifies it for tag support.
        // The actual tagging is tested via clearCacheAllUsesTagsWhenAvailable.

        $cache = $this->createMock(TagAwareAdapterInterface::class);

        $provider = new ActivityGraphProvider(7, 'bottom', true, 300, $cache);

        // Verify the cache is available
        $this->assertTrue($provider->isCacheAvailable());

        // Verify clearCache with tags works (this proves tag support detection)
        $cache->expects($this->once())
            ->method('invalidateTags')
            ->with([ActivityGraphProvider::CACHE_TAG])
            ->willReturn(true)
        ;

        $this->assertTrue($provider->clearCache());
    }

    #[Test]
    public function testDoesNotUseCacheWhenDisabled(): void
    {
        $cache = $this->createMock(CacheItemPoolInterface::class);
        $cache->expects($this->never())->method('getItem');

        $provider = new ActivityGraphProvider(7, 'bottom', false, 300, $cache);
        $reader = $this->createReader();

        $provider->getActivityData(Post::class, $reader);
    }

    #[Test]
    public function testClearCacheReturnsFalseWithoutCache(): void
    {
        $provider = new ActivityGraphProvider(7, 'bottom', true, 300);

        $this->assertFalse($provider->clearCache());
        $this->assertFalse($provider->clearCache('App\Entity\User'));
    }

    #[Test]
    public function testClearCacheForEntityDeletesItem(): void
    {
        $cache = $this->createMock(CacheItemPoolInterface::class);
        $cache->expects($this->once())
            ->method('deleteItem')
            ->willReturn(true)
        ;

        $provider = new ActivityGraphProvider(7, 'bottom', true, 300, $cache);

        $this->assertTrue($provider->clearCache('App\Entity\User'));
    }

    #[Test]
    public function testClearCacheForEntityLeavesNoValueOfTheEntity(): void
    {
        $provider = new ActivityGraphProvider(7, 'bottom', true, 300, new ArrayAdapter());
        $calls = 0;
        $read = static function () use ($provider, &$calls): array {
            $compute = static function () use (&$calls): int {
                return ++$calls;
            };

            return [
                $provider->getActionCount('App\Entity\User', $compute),
                $provider->getFilteredActionCount('App\Entity\User', ['type' => 'update'], $compute),
                $provider->getFilterOptions('App\Entity\User', static fn (): array => [$compute()]),
                $provider->rememberPerDatabase('authors.', 'App\Entity\Post#1', ['App\Entity\Post', 'App\Entity\User'], $compute),
            ];
        };

        $this->assertSame([1, 2, [3], 4], $read());
        $this->assertSame([1, 2, [3], 4], $read(), 'Read from the cache.');
        $this->assertTrue($provider->clearCache('App\Entity\User'));
        $this->assertSame([5, 6, [7], 8], $read(), 'The authors of the histories it is attached to too.');
        $this->assertTrue($provider->clearCache('App\Entity\Post'));
        $this->assertSame([5, 6, [7], 9], $read());
    }

    #[Test]
    public function testACachedValueOfAnotherShapeIsComputedAgain(): void
    {
        $cache = new ArrayAdapter();
        $item = $cache->getItem('key');
        $cache->save($item->set('not a count'));
        $provider = new ActivityGraphProvider(7, 'bottom', true, 300, $cache);

        $this->assertSame(3, $provider->remember('key', static fn (): int => 3, \is_int(...)));
        $this->assertSame(3, $cache->getItem('key')->get(), 'And stored again.');
    }

    #[Test]
    public function testActionCountIsCached(): void
    {
        $provider = new ActivityGraphProvider(7, 'bottom', true, 300, new ArrayAdapter());
        $calls = 0;
        $count = static function () use (&$calls): int {
            return 10 + ++$calls;
        };

        $this->assertSame(11, $provider->getActionCount('App\Entity\User', $count));
        $this->assertSame(11, $provider->getActionCount('App\Entity\User', $count), 'Read from the cache.');
        $this->assertSame(12, new ActivityGraphProvider(7, 'bottom', false, 300, new ArrayAdapter())->getActionCount('App\Entity\User', $count), 'Computed when the cache is disabled.');
    }

    #[Test]
    public function testFilterOptionsAreCachedAndClearedWithTheirEntity(): void
    {
        $provider = new ActivityGraphProvider(7, 'bottom', true, 300, new ArrayAdapter());
        $calls = 0;
        $compute = static function () use (&$calls): array {
            return ['calls' => ++$calls];
        };

        $this->assertSame(['calls' => 1], $provider->getFilterOptions('App\Entity\User', $compute));
        $this->assertSame(['calls' => 1], $provider->getFilterOptions('App\Entity\User', $compute), 'Read from the cache.');
        $this->assertSame(['calls' => 2], $provider->getFilterOptions('App\Entity\Post', $compute), 'One entry per entity.');

        $this->assertTrue($provider->clearCache('App\Entity\User'));
        $this->assertSame(['calls' => 3], $provider->getFilterOptions('App\Entity\User', $compute));
        $this->assertSame(['calls' => 2], $provider->getFilterOptions('App\Entity\Post', $compute), 'The other entities keep theirs.');
    }

    #[Test]
    public function testFilteredActionCountsAreCachedPerFiltersAndClearedWithTheirEntity(): void
    {
        $provider = new ActivityGraphProvider(7, 'bottom', true, 300, new TagAwareAdapter(new ArrayAdapter()));
        $calls = 0;
        $count = static function () use (&$calls): int {
            return ++$calls;
        };

        $this->assertSame(1, new ActivityGraphProvider(7, 'bottom', false, 300, new ArrayAdapter())->getFilteredActionCount('App\Entity\User', ['type' => 'update'], $count), 'Computed when the cache is disabled.');
        $this->assertSame(2, new ActivityGraphProvider(7, 'bottom', false, 300, new ArrayAdapter())->getFilteredActionCount('App\Entity\User', ['type' => 'update'], $count), 'Every time.');
        $calls = 0;

        $this->assertSame(1, $provider->getFilteredActionCount('App\Entity\User', ['type' => 'update', 'user' => '1'], $count));
        $this->assertSame(1, $provider->getFilteredActionCount('App\Entity\User', ['user' => '1', 'type' => 'update'], $count), 'The order of the filters does not matter.');
        $this->assertSame(2, $provider->getFilteredActionCount('App\Entity\User', ['type' => 'insert'], $count), 'One entry per filters.');
        $this->assertSame(3, $provider->getFilteredActionCount('App\Entity\Post', ['type' => 'update', 'user' => '1'], $count), 'And per entity.');

        $this->assertTrue($provider->clearCache('App\Entity\User'));
        $this->assertSame(4, $provider->getFilteredActionCount('App\Entity\User', ['type' => 'update', 'user' => '1'], $count), 'Cleared with its entity.');
        $this->assertSame(4, $provider->getFilteredActionCount('App\Entity\User', ['type' => 'update', 'user' => '1'], $count), 'Then cached again.');
        $this->assertSame(3, $provider->getFilteredActionCount('App\Entity\Post', ['type' => 'update', 'user' => '1'], $count), 'The other entities keep theirs.');

        $this->assertTrue($provider->clearCache());
        $this->assertSame(5, $provider->getFilteredActionCount('App\Entity\Post', ['type' => 'update', 'user' => '1'], $count), 'And with the whole cache.');
    }

    #[Test]
    public function testClearCacheAllUsesTagsWhenAvailable(): void
    {
        $cache = $this->createMock(TagAwareAdapterInterface::class);
        $cache->expects($this->once())
            ->method('invalidateTags')
            ->with([ActivityGraphProvider::CACHE_TAG])
            ->willReturn(true)
        ;

        $provider = new ActivityGraphProvider(7, 'bottom', true, 300, $cache);

        $this->assertTrue($provider->clearCache());
    }

    #[Test]
    public function testClearCacheAllReturnsFalseWithoutTagSupport(): void
    {
        $cache = $this->createStub(CacheItemPoolInterface::class);

        $provider = new ActivityGraphProvider(7, 'bottom', true, 300, $cache);

        $this->assertFalse($provider->clearCache());
    }

    #[Test]
    public function testIsCacheAvailableReturnsCorrectValue(): void
    {
        $cache = $this->createStub(CacheItemPoolInterface::class);

        $providerWithCache = new ActivityGraphProvider(7, 'bottom', true, 300, $cache);
        $providerWithoutCache = new ActivityGraphProvider(7, 'bottom', true, 300);
        $providerDisabled = new ActivityGraphProvider(7, 'bottom', false, 300, $cache);

        $this->assertTrue($providerWithCache->isCacheAvailable());
        $this->assertFalse($providerWithoutCache->isCacheAvailable());
        $this->assertFalse($providerDisabled->isCacheAvailable());
    }

    #[Test]
    public function testDaysPropertyReturnsConfiguredValue(): void
    {
        $provider = new ActivityGraphProvider(14, 'bottom', false, 300);

        $this->assertSame(14, $provider->days);
    }

    public function testCountsActionsNotEntries(): void
    {
        $this->setupEntities();
        $reader = $this->createReader();
        $connection = $this->provider->getStorageServiceForEntity(Post::class)->getEntityManager()->getConnection();
        $table = $reader->getEntityAuditTableName(Post::class);
        $today = new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
        $connection->executeStatement('UPDATE '.$table.' SET created_at = :date', ['date' => $today->format('Y-m-d').' 12:00:00']);
        $query = $reader->createQuery(Post::class, ['page_size' => null]);
        $this->assertGreaterThan($query->countTransactions(), $query->count(), 'An action of the fixtures writes several entries.');

        $data = new ActivityGraphProvider(7, 'bottom', false, 300)->getActivityDataWithRaw(Post::class, $reader);

        $this->assertSame([0, 0, 0, 0, 0, 0, $query->countTransactions()], $data['raw']);
    }

    public function testAReadScopeCountsInItsScopeWithoutTheCache(): void
    {
        $this->setupEntities();
        $reader = $this->createReader();
        $connection = $this->provider->getStorageServiceForEntity(Post::class)->getEntityManager()->getConnection();
        $table = $reader->getEntityAuditTableName(Post::class);
        $today = new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
        $connection->executeStatement('UPDATE '.$table.' SET created_at = :date', ['date' => $today->format('Y-m-d').' 12:00:00']);
        $all = $reader->createQuery(Post::class, ['page_size' => null])->countTransactions();
        $scoped = $reader->createQuery(Post::class, ['object_id' => '1', 'page_size' => null])->countTransactions();
        $this->assertGreaterThan($scoped, $all, 'The scope hides actions.');

        $graph = new ActivityGraphProvider(7, 'bottom', true, 300, new ArrayAdapter());
        $scope = static function (Query $query): void {
            $query->addFilter(new SimpleFilter(Query::OBJECT_ID, '1'));
        };

        $this->provider->getConfiguration()->setReadScope($scope);
        $this->assertSame($scoped, $graph->getActivityDataWithRaw(Post::class, $reader)['raw'][6], 'Counted in the scope.');

        $this->provider->getConfiguration()->setReadScope(null);
        $this->assertSame($all, $graph->getActivityDataWithRaw(Post::class, $reader)['raw'][6], 'The scoped count is not cached.');

        $this->provider->getConfiguration()->setReadScope($scope);
        $this->assertSame($scoped, $graph->getActivityDataWithRaw(Post::class, $reader)['raw'][6], 'The cached count is not read in a scope.');
    }

    public function testDatesMatchDailyCountsInTheAuditTimezone(): void
    {
        $this->setupEntities();
        $reader = $this->createReader();
        $connection = $this->provider->getStorageServiceForEntity(Post::class)->getEntityManager()->getConnection();
        $table = $reader->getEntityAuditTableName(Post::class);
        $ids = $connection->fetchFirstColumn('SELECT id FROM '.$table.' ORDER BY id');
        $connection->executeStatement('UPDATE '.$table.' SET created_at = :date', ['date' => '2000-01-01 00:00:00']);
        $today = new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
        $firstDay = $today->modify('-6 days')->format('Y-m-d');
        $lastDay = $today->format('Y-m-d');
        $connection->update($table, ['created_at' => $firstDay.' 00:00:00'], ['id' => $ids[0]]);
        $connection->update($table, ['created_at' => $lastDay.' 23:59:59'], ['id' => $ids[1]]);

        $originalTimezone = date_default_timezone_get();
        $utcHour = (int) new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('H');
        date_default_timezone_set($utcHour < 12 ? 'Etc/GMT+12' : 'Pacific/Kiritimati');

        try {
            $provider = new ActivityGraphProvider(7, 'bottom', false, 300);
            $data = $provider->getActivityDataWithRaw(Post::class, $reader);
        } finally {
            date_default_timezone_set($originalTimezone);
        }

        $this->assertSame([1, 0, 0, 0, 0, 0, 1], $data['raw']);
        $this->assertSame([100, 0, 0, 0, 0, 0, 100], $data['normalized']);
        $this->assertCount(7, $data['dates']);
        foreach ($data['dates'] as $index => $date) {
            $this->assertSame($today->modify('-'.(6 - $index).' days')->format('Y-m-d'), $date);
        }
    }
}
