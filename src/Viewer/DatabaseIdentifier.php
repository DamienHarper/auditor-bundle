<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Viewer;

use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;

/**
 * Identifies the database the audit entries of an entity are read from, for the keys of the viewer cache: an
 * application may switch databases (one per tenant) behind a single connection.
 */
final readonly class DatabaseIdentifier
{
    /**
     * Connection parameters that tell a server or a file from another.
     */
    private const array PARAMETERS = ['host', 'port', 'unix_socket', 'path', 'dbname', 'service', 'servicename', 'instancename', 'connectstring'];

    public function __construct(private DoctrineProvider $provider) {}

    /**
     * Not kept from one call to the next: the database may be switched in between, on the same connection (USE,
     * SET search_path) or not.
     *
     * @param list<string> $entities
     */
    public function identify(array $entities): string
    {
        $connections = [];
        foreach ($entities as $entity) {
            $connection = $this->provider->getStorageServiceForEntity($entity)->getEntityManager()->getConnection();
            $connections[spl_object_id($connection)] = $connection;
        }

        return hash('xxh128', serialize(\array_map($this->describe(...), array_values($connections))));
    }

    /**
     * @return list<mixed>
     */
    private function describe(Connection $connection): array
    {
        $parameters = $connection->getParams();
        // a primary / replica connection holds those of its servers apart
        $primary = $parameters['primary'] ?? null;
        $parameters = \is_array($primary) ? $primary : $parameters;

        // the parameters do not tell everything: a wrapper, a middleware or a statement may have switched since
        return [
            \array_map(static fn (string $name): mixed => $parameters[$name] ?? null, self::PARAMETERS),
            $this->currentDatabase($connection),
        ];
    }

    private function currentDatabase(Connection $connection): mixed
    {
        $platform = $connection->getDatabasePlatform();

        return match (true) {
            // the schemas of the search path too: one per tenant is common
            $platform instanceof PostgreSQLPlatform => $connection->fetchNumeric("SELECT CURRENT_DATABASE(), ARRAY_TO_STRING(CURRENT_SCHEMAS(false), ',')"),
            // DBAL always answers "main"
            $platform instanceof SQLitePlatform => $connection->fetchOne("SELECT file FROM pragma_database_list WHERE name = 'main'"),
            // the default schema of the login too
            $platform instanceof SQLServerPlatform => $connection->fetchNumeric('SELECT DB_NAME(), SCHEMA_NAME()'),
            default => $connection->getDatabase(),
        };
    }
}
