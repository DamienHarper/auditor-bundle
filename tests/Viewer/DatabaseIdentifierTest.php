<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Viewer;

use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Service\StorageService;
use DH\AuditorBundle\Viewer\ActivityGraphProvider;
use DH\AuditorBundle\Viewer\DatabaseIdentifier;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQL84Platform;
use Doctrine\DBAL\Platforms\PostgreSQL120Platform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * @internal
 */
#[Small]
final class DatabaseIdentifierTest extends TestCase
{
    private const string ENTITY = 'App\Entity\Post';

    /**
     * @var list<string>
     */
    private array $files = [];

    protected function tearDown(): void
    {
        \array_map(unlink(...), array_filter($this->files, is_file(...)));
        parent::tearDown();
    }

    public function testTheCachedValuesOfADatabaseAreNotReadInAnother(): void
    {
        $first = $this->file();
        $second = $this->file();
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $first]);
        $cache = $this->cache($connection);

        $read = static fn (int $tenant): array => [
            $cache->getActionCount(self::ENTITY, static fn (): int => $tenant),
            $cache->getFilteredActionCount(self::ENTITY, ['type' => 'update'], static fn (): int => $tenant),
            $cache->getFilterOptions(self::ENTITY, static fn (): array => ['users' => [$tenant]]),
            $cache->rememberPerDatabase('dh_auditor.authors.', self::ENTITY.'#1#1', [self::ENTITY], static fn (): string => 'user '.$tenant),
        ];
        $expected = static fn (int $tenant): array => [$tenant, $tenant, ['users' => [$tenant]], 'user '.$tenant];

        $this->assertSame($expected(1), $read(1));
        $this->assertSame($expected(1), $read(-1), 'Read from the cache.');

        $this->switchTo($connection, $second);
        $this->assertSame($expected(2), $read(2), 'Another database behind the same connection.');
        $this->assertSame($expected(2), $read(-1), 'It has its own cached values.');

        $this->switchTo($connection, $first);
        $this->assertSame($expected(1), $read(-1), 'The first one keeps its own.');

        $this->assertTrue($cache->clearCache(self::ENTITY));
        $this->assertSame($expected(3), $read(3), 'Cleared.');
        $this->switchTo($connection, $second);
        $this->assertSame($expected(4), $read(4), 'In every database: the console is not connected to that of a tenant.');
    }

    public function testTheParametersTellTheServersApart(): void
    {
        $params = ['driver' => 'pdo_mysql', 'host' => 'one', 'port' => 3_306, 'dbname' => 'app', 'user' => 'app', 'password' => 'secret'];
        $identify = fn (array $params): string => $this->identify($this->connection(new MySQL84Platform(), $params, 'app'));

        $this->assertSame($identify($params), $identify(['user' => 'other', 'password' => 'other'] + $params), 'Credentials may rotate.');
        $this->assertNotSame($identify($params), $identify(['host' => 'two'] + $params));
        $this->assertNotSame($identify($params), $identify(['port' => 3_307] + $params));

        $replicated = static fn (string $host): array => ['driver' => 'pdo_mysql', 'primary' => ['host' => $host] + $params, 'replica' => [$params]];
        $this->assertSame($identify($params), $identify($replicated('one')), 'The primary server names the database.');
        $this->assertNotSame($identify($params), $identify($replicated('two')));
    }

    /**
     * @param list<string>|string $first
     * @param list<string>|string $second
     */
    #[DataProvider('provideTheDatabaseIsAskedForItsNameCases')]
    public function testTheDatabaseIsAskedForItsName(AbstractPlatform $platform, array|string $first, array|string $second): void
    {
        $params = ['host' => 'localhost', 'dbname' => 'app'];
        $identifier = $this->identify($this->connection($platform, $params, $first));

        $this->assertSame($identifier, $this->identify($this->connection($platform, $params, $first)));
        $this->assertNotSame($identifier, $this->identify($this->connection($platform, $params, $second)), 'Switched by a statement, unseen by the parameters.');
    }

    /**
     * @return iterable<string, array{AbstractPlatform, list<string>|string, list<string>|string}>
     */
    public static function provideTheDatabaseIsAskedForItsNameCases(): iterable
    {
        yield 'MySQL, USE' => [new MySQL84Platform(), 'tenant_1', 'tenant_2'];

        // DBAL names every SQLite database "main"
        yield 'SQLite, a file set at connection time' => [new SQLitePlatform(), 'one.db', 'two.db'];

        yield 'SQL Server, default schema of the login' => [new SQLServerPlatform(), ['app', 'tenant_1'], ['app', 'tenant_2']];

        yield 'PostgreSQL, SET search_path' => [new PostgreSQL120Platform(), ['app', 'tenant_1,public'], ['app', 'tenant_2,public']];
    }

    public function testTheDatabaseIsNotAskedWithoutCache(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method($this->anything());
        $cache = new ActivityGraphProvider(7, 'bottom', false, 300, new ArrayAdapter(), true, new DatabaseIdentifier($this->provider($connection)));

        $this->assertSame(1, $cache->getActionCount(self::ENTITY, static fn (): int => 1));
        $this->assertSame(2, $cache->getActionCount(self::ENTITY, static fn (): int => 2));
    }

    public function testEveryDatabaseOfTheEntitiesCounts(): void
    {
        $connections = [
            'post' => DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->file()]),
            'comment' => DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->file()]),
        ];
        $provider = new DoctrineProvider(new Configuration(['storage_mapper' => static fn (string $entity, array $services): StorageService => $services[$entity]]));
        foreach ($connections as $name => $connection) {
            $provider->registerStorageService($this->storageService($name, $connection));
        }

        $identifier = new DatabaseIdentifier($provider);
        $post = $identifier->identify(['post']);
        $both = $identifier->identify(['post', 'comment']);
        $this->assertNotSame($post, $both);

        $this->switchTo($connections['comment'], $this->file());
        $this->assertSame($post, $identifier->identify(['post']));
        $this->assertNotSame($both, $identifier->identify(['post', 'comment']), 'The attached entities are stored in another database.');
    }

    private function identify(Connection $connection): string
    {
        return new DatabaseIdentifier($this->provider($connection))->identify([self::ENTITY]);
    }

    private function cache(Connection $connection): ActivityGraphProvider
    {
        return new ActivityGraphProvider(7, 'bottom', true, 300, new ArrayAdapter(), true, new DatabaseIdentifier($this->provider($connection)));
    }

    private function provider(Connection $connection): DoctrineProvider
    {
        $provider = new DoctrineProvider(new Configuration([]));
        $provider->registerStorageService($this->storageService('default', $connection));

        return $provider;
    }

    private function storageService(string $name, Connection $connection): StorageService
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);

        return new StorageService($name, $entityManager);
    }

    /**
     * @param array<string, mixed> $params
     * @param list<string>|string  $database what the server answers
     */
    private function connection(AbstractPlatform $platform, array $params, array|string $database): Connection
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getParams')->willReturn($params);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $connection->method(match (true) {
            \is_array($database) => 'fetchNumeric',
            $platform instanceof SQLitePlatform => 'fetchOne',
            default => 'getDatabase',
        })->willReturn($database);

        return $connection;
    }

    /**
     * As a multi-tenant application does it: the same connection object, other parameters.
     */
    private function switchTo(Connection $connection, string $file): void
    {
        $connection->close();
        new \ReflectionProperty(Connection::class, 'params')->setValue($connection, ['path' => $file] + $connection->getParams());
    }

    private function file(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'dh_auditor_');
        $this->assertIsString($file);

        return $this->files[] = $file;
    }
}
