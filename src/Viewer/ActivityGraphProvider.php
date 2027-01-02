<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Viewer;

use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\DateRangeFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Provides activity graph data for audited entities, and holds the cache of the viewer ("viewer.cache" option): its
 * action counts and filter lists are cached with the graph disabled ($enabled false) too.
 */
final readonly class ActivityGraphProvider
{
    public const string CACHE_TAG = 'dh_auditor.activity';

    private const string CACHE_KEY_PREFIX = 'dh_auditor.activity.v4.';

    private const string ACTION_COUNT_CACHE_KEY_PREFIX = 'dh_auditor.actions.v2.';

    private const string FILTER_OPTIONS_CACHE_KEY_PREFIX = 'dh_auditor.filter_options.v1.';

    private const string FILTERED_ACTION_COUNT_CACHE_KEY_PREFIX = 'dh_auditor.filtered_actions.v1.';

    /**
     * Generation of the cached values of an entity, part of their keys: clearCache() deletes it, which leaves the values
     * of the previous generation unread until they expire, on any pool and for every database.
     */
    private const string GENERATION_KEY_PREFIX = 'dh_auditor.generation.v1.';

    /**
     * Ten years.
     */
    private const int GENERATION_TTL = 315_360_000;

    public function __construct(
        public private(set) int $days,
        public private(set) string $layout,
        private bool $cacheEnabled,
        private int $cacheTtl,
        private ?CacheItemPoolInterface $cache = null,
        public private(set) bool $enabled = true,
        private ?DatabaseIdentifier $databaseIdentifier = null,
    ) {}

    /**
     * Get activity data for an entity.
     *
     * @return array<int> Array of N values (0-100) representing normalized activity
     */
    public function getActivityData(string $entity, Reader $reader): array
    {
        return $this->getActivityDataWithRaw($entity, $reader)['normalized'];
    }

    /**
     * Get activity data for an entity with both normalized and raw values.
     *
     * @return array{normalized: array<int>, raw: array<int>, dates: list<string>} Values and their calendar dates
     */
    public function getActivityDataWithRaw(string $entity, Reader $reader): array
    {
        /** @var Configuration $configuration */
        $configuration = $reader->getProvider()->getConfiguration();
        if (null !== $configuration->getReadScope()) {
            // a read scope depends on the reader (a tenant…): its counts are not shared through the cache
            return $this->computeActivityData($entity, $reader);
        }

        return $this->rememberPerDatabase(self::CACHE_KEY_PREFIX, $entity, [$entity], fn (): array => $this->computeActivityData($entity, $reader));
    }

    /**
     * Number of actions of an entity, as its entity stream counts them, kept in the activity cache (same lifetime and
     * tag) when it is enabled.
     *
     * @param \Closure(): int $count
     */
    public function getActionCount(string $entity, \Closure $count): int
    {
        return $this->rememberPerDatabase(self::ACTION_COUNT_CACHE_KEY_PREFIX, $entity, [$entity], $count, \is_int(...));
    }

    /**
     * Number of actions of the entity stream of an entity with filters (non-empty values only, any order), kept in the
     * activity cache when it is enabled and cleared with the entity by clearCache().
     *
     * @param array<string, mixed> $filters
     * @param \Closure(): int      $count
     */
    public function getFilteredActionCount(string $entity, array $filters, \Closure $count): int
    {
        ksort($filters);

        return $this->rememberPerDatabase(self::FILTERED_ACTION_COUNT_CACHE_KEY_PREFIX, $entity.'?'.http_build_query($filters), [$entity], $count, \is_int(...));
    }

    /**
     * Filter options of the entity stream of an entity (types, users and changed fields), kept in the activity cache
     * when it is enabled.
     *
     * @template T of array
     *
     * @param \Closure(): T $compute
     *
     * @return T
     */
    public function getFilterOptions(string $entity, \Closure $compute): array
    {
        return $this->rememberPerDatabase(self::FILTER_OPTIONS_CACHE_KEY_PREFIX, $entity, [$entity], $compute, \is_array(...));
    }

    /**
     * Same as remember(), one value per database, cleared with any of the entities: the key is made of the prefix, the
     * subject, the databases the entries of the entities are read from and their generations. Whatever is computed from
     * audit entries goes through it.
     *
     * @template T
     *
     * @param list<string>               $entities
     * @param \Closure(): T              $compute
     * @param null|\Closure(mixed): bool $valid
     *
     * @return T
     */
    public function rememberPerDatabase(string $prefix, string $subject, array $entities, \Closure $compute, ?\Closure $valid = null): mixed
    {
        // the database is not asked for its name when nothing is cached
        return $this->isCacheAvailable() ? $this->remember($this->getCacheKey($prefix, $subject, $entities), $compute, $valid) : $compute();
    }

    /**
     * Computes a value, or reads it from the activity cache (same lifetime and tag) when it is enabled. A cached value
     * that $valid rejects (written by another version, another shape) is computed again.
     *
     * @template T
     *
     * @param \Closure(): T              $compute
     * @param null|\Closure(mixed): bool $valid
     *
     * @return T
     */
    public function remember(string $key, \Closure $compute, ?\Closure $valid = null): mixed
    {
        if (!$this->cacheEnabled || !$this->cache instanceof CacheItemPoolInterface) {
            return $compute();
        }

        $item = $this->cache->getItem($key);
        if ($item->isHit() && (!$valid instanceof \Closure || $valid($item->get()))) {
            return $item->get();
        }

        $value = $compute();
        $item->expiresAfter($this->cacheTtl);
        $this->save($item, $value);

        return $value;
    }

    /**
     * Clear the cache of the viewer.
     *
     * For one entity: its graph, its action count, its filter options, its filtered counts and the authors of the
     * histories it is part of, whatever the database they were read from.
     *
     * @param null|string $entity Clear cache for a specific entity, or all if null
     *
     * @return bool True if cache was cleared successfully
     */
    public function clearCache(?string $entity = null): bool
    {
        if (!$this->cache instanceof CacheItemPoolInterface) {
            return false;
        }

        if (null !== $entity) {
            return $this->cache->deleteItem(self::generationKey($entity));
        }

        if ($this->cache instanceof TagAwareAdapterInterface) {
            return $this->cache->invalidateTags([self::CACHE_TAG]);
        }

        // Cannot clear all without tags support
        return false;
    }

    /**
     * Check if cache is available and enabled.
     */
    public function isCacheAvailable(): bool
    {
        return $this->cacheEnabled && $this->cache instanceof CacheItemPoolInterface;
    }

    /**
     * @param list<string> $entities
     */
    private function getCacheKey(string $prefix, string $subject, array $entities): string
    {
        return $prefix.md5(serialize([$subject, $this->databaseIdentifier?->identify($entities), $this->generations($entities)]));
    }

    /**
     * Read in one go: a history has one per entity that can be attached to it.
     *
     * @param list<string> $entities
     *
     * @return list<string>
     */
    private function generations(array $entities): array
    {
        \assert($this->cache instanceof CacheItemPoolInterface);

        $generations = [];

        /** @var CacheItemInterface $item */
        foreach ($this->cache->getItems(\array_map(self::generationKey(...), $entities)) as $item) {
            $generation = $item->isHit() ? $item->get() : null;
            if (!\is_string($generation)) {
                $generation = bin2hex(random_bytes(8));
                // explicit, as a pool may have a default lifetime: the values of an entity expire on their own
                $item->expiresAfter(self::GENERATION_TTL);
                $this->save($item, $generation);
            }

            $generations[$item->getKey()] = $generation;
        }

        // a pool may give them in any order
        ksort($generations);

        return array_values($generations);
    }

    private static function generationKey(string $entity): string
    {
        return self::GENERATION_KEY_PREFIX.md5($entity);
    }

    private function save(CacheItemInterface $item, mixed $value): void
    {
        $item->set($value);
        if ($item instanceof ItemInterface && $this->cache instanceof TagAwareAdapterInterface) {
            $item->tag([self::CACHE_TAG]);
        }

        $this->cache?->save($item);
    }

    /**
     * Compute activity data from the database: the number of actions (transactions) of each day, as the entity stream
     * of that day counts them (its entity alone in a single-table inheritance, in the read scope when there is one).
     *
     * @return array{normalized: array<int>, raw: array<int>, dates: list<string>} Values and their calendar dates
     */
    private function computeActivityData(string $entity, Reader $reader): array
    {
        $timezone = $reader->getProvider()->getAuditor()->getConfiguration()->timezone;
        $today = new \DateTimeImmutable('today', new \DateTimeZone($timezone));
        $minDate = $today->modify(\sprintf('-%d days', $this->days - 1));

        $countsByDate = $reader->createQuery($entity, ['page_size' => null])
            ->addFilter(new DateRangeFilter(Query::CREATED_AT, $minDate))
            ->countTransactionsByDay()
        ;

        // Generate raw values for the last N days
        $raw = [];
        $dates = [];
        $max = 0;
        for ($i = $this->days - 1; $i >= 0; --$i) {
            $date = $today->modify(\sprintf('-%d days', $i))->format('Y-m-d');
            $dates[] = $date;
            $count = $countsByDate[$date] ?? 0;
            $raw[] = $count;
            $max = max($max, $count);
        }

        // Normalize to 0-100
        $normalized = $raw;
        if ($max > 0) {
            $normalized = \array_map(static fn (int $v): int => (int) round(($v / $max) * 100), $raw);
        }

        return [
            'normalized' => $normalized,
            'raw' => $raw,
            'dates' => $dates,
        ];
    }
}
