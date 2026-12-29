<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Profiler;

use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\DataCollector\AbstractDataCollector;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\DataCollector\LateDataCollectorInterface;

/**
 * Panel of the profiler: the changes that have been audited and the ones that have not, with the reason.
 *
 * @phpstan-import-type Row from Change
 *
 * @phpstan-type Write array{connection: string, class: string, sql: string, count: int, audited: int, changes: int, reason: ?string}
 *
 * @internal
 */
final class AuditorDataCollector extends AbstractDataCollector implements LateDataCollectorInterface
{
    /**
     * @param \Closure(): DoctrineProvider $provider
     * @param \Closure(): ManagerRegistry  $registry
     */
    public function __construct(
        private readonly ChangeRecorder $recorder,
        private readonly \Closure $provider,
        private readonly \Closure $registry,
    ) {}

    /**
     * Everything is read in lateCollect(): a listener of kernel.terminate may still flush.
     */
    public function collect(Request $request, Response $response, ?\Throwable $exception = null): void {}

    public function lateCollect(): void
    {
        $audited = [];
        $notAudited = [];
        foreach ($this->recorder->getRows() as $row) {
            if (Outcome::Audited->value === $row['outcome']) {
                $audited[] = $row;
            } else {
                $notAudited[] = $row;
            }
        }

        // the ones to look at first
        usort($notAudited, static fn (array $a, array $b): int => $b['suspicious'] <=> $a['suspicious']);

        $writes = [];
        $auditedWrites = [];
        $failure = $this->recorder->getFailure();

        try {
            [$writes, $auditedWrites] = $this->directWrites();
        } catch (\Throwable $throwable) {
            // an invalid configuration, maybe: the profile must be saved nevertheless
            $failure ??= $throwable->getMessage();
        }

        $this->data = [
            'audited' => $audited,
            'not_audited' => $notAudited,
            'direct_writes' => $writes,
            'audited_direct_writes' => $auditedWrites,
            'truncated' => $this->recorder->isTruncated(),
            'failure' => $failure,
        ];
    }

    /**
     * Changes, or entries without change of a flush, written in the audit log.
     *
     * @return list<Row>
     */
    public function getAudited(): array
    {
        return $this->data['audited'] ?? []; // @phpstan-ignore return.type
    }

    /**
     * @return list<Row>
     */
    public function getNotAudited(): array
    {
        return $this->data['not_audited'] ?? []; // @phpstan-ignore return.type
    }

    /**
     * Statements run outside of a flush on the tables of the audited entities, whose changes are not audited, or not
     * at each run, with the reason.
     *
     * @return list<Write>
     */
    public function getDirectWrites(): array
    {
        return $this->data['direct_writes'] ?? []; // @phpstan-ignore return.type
    }

    /**
     * Statements run outside of a flush on the tables of the audited entities, whose changes are audited at each run
     * (`direct_queries: 'audit'`).
     *
     * @return list<Write>
     */
    public function getAuditedDirectWrites(): array
    {
        return $this->data['audited_direct_writes'] ?? []; // @phpstan-ignore return.type
    }

    public function isTruncated(): bool
    {
        return true === ($this->data['truncated'] ?? false);
    }

    /**
     * Why the panel is incomplete, null when it is not.
     */
    public function getFailure(): ?string
    {
        return $this->data['failure'] ?? null; // @phpstan-ignore return.type
    }

    public function getEntryCount(): int
    {
        return array_sum(array_column($this->getAudited(), 'entries'));
    }

    /**
     * Whether changes are missing from the audit log for a reason the application probably did not choose.
     */
    public function isSuspicious(): bool
    {
        return null !== $this->getFailure() || [] !== $this->getDirectWrites() || \in_array(true, array_column($this->getNotAudited(), 'suspicious'), true);
    }

    public function isEmpty(): bool
    {
        return null === $this->getFailure() && !$this->isTruncated() && [] === $this->getAudited() && [] === $this->getNotAudited() && [] === $this->getDirectWrites() && [] === $this->getAuditedDirectWrites();
    }

    #[\Override]
    public function getName(): string
    {
        return 'dh_auditor';
    }

    #[\Override]
    public static function getTemplate(): string
    {
        return '@DHAuditor/Collector/auditor.html.twig';
    }

    /**
     * @return array{list<Write>, list<Write>} the ones not audited at each run, and the others
     */
    private function directWrites(): array
    {
        $recorded = $this->recorder->getDirectWrites();
        if ([] === $recorded) {
            return [[], []];
        }

        $tables = $this->auditedTables();
        $writes = [];
        foreach ($recorded as $write) {
            $class = $tables[$write->connectionName][$write->table] ?? null;
            if (null !== $class) {
                $key = $write->connectionName."\0".$write->sql;
                $writes[$key] ??= ['connection' => $write->connectionName, 'class' => $class, 'sql' => $write->sql, 'count' => 0, 'audited' => 0, 'reported' => 0, 'not_audited' => 0, 'changes' => 0, 'unsupported' => null];
                $writes[$key]['count'] += $write->count;
                $writes[$key]['audited'] += $write->audited;
                $writes[$key]['reported'] += $write->reported;
                $writes[$key]['not_audited'] += $write->notAudited;
                $writes[$key]['changes'] += $write->changes;
                $writes[$key]['unsupported'] ??= $write->reason;
            }
        }

        $configuration = ($this->provider)()->getConfiguration();
        \assert($configuration instanceof Configuration);
        $mode = $configuration->getDirectQueries();

        $notAudited = [];
        $audited = [];
        foreach ($writes as $write) {
            $row = ['connection' => $write['connection'], 'class' => $write['class'], 'sql' => $write['sql'], 'count' => $write['count'], 'audited' => $write['audited'], 'changes' => $write['changes'], 'reason' => null];
            if ($write['audited'] >= $write['count']) {
                $audited[] = $row;

                continue;
            }

            $reasons = [];
            if ($write['reported'] > 0) {
                $reasons[] = 'reported by a warning ("direct_queries" is "warn")';
            }

            if ($write['not_audited'] > 0) {
                $reasons[] = 'run without audit, '.($write['unsupported'] ?? 'it cannot be audited').' ("direct_queries_unsupported" is "log")';
            }

            if ($write['count'] > $write['audited'] + $write['reported'] + $write['not_audited']) {
                $reasons[] = match (true) {
                    Configuration::DIRECT_QUERIES_IGNORE === $mode => '"direct_queries" is "ignore": only the changes made by a flush are audited',
                    WriteStatement::isInsert($write['sql']) => 'an INSERT statement is not audited, even with "direct_queries"',
                    default => 'not seen by "direct_queries" (see the limits of its detection)',
                };
            }

            $row['reason'] = ($write['audited'] > 0 ? \sprintf('%d of %d runs audited; ', $write['audited'], $write['count']) : '').implode('; ', $reasons);
            $notAudited[] = $row;
        }

        return [$notAudited, $audited];
    }

    /**
     * @return array<string, array<string, class-string>> audited entities by connection name and table
     */
    private function auditedTables(): array
    {
        $provider = ($this->provider)();
        $registry = ($this->registry)();
        $configuration = $provider->getConfiguration();
        \assert($configuration instanceof Configuration);

        $tables = [];
        foreach (array_keys($registry->getConnectionNames()) as $connectionName) {
            foreach ($provider->getAuditingServices() as $service) {
                \assert($service instanceof AuditingService);
                $entityManager = $service->getEntityManager();
                if ($entityManager->getConnection() !== $registry->getConnection($connectionName)) {
                    continue;
                }

                foreach (array_keys($configuration->getEntities()) as $class) {
                    if (!class_exists($class) || $entityManager->getMetadataFactory()->isTransient($class) || !$provider->isAudited($class)) {
                        continue;
                    }

                    $metadata = $entityManager->getClassMetadata($class);
                    $schema = $metadata->getSchemaName();
                    $table = (null === $schema ? '' : $schema.'.').$metadata->getTableName();
                    $tables[$connectionName][WriteStatement::normalize($table)] = $class;
                }
            }
        }

        return $tables;
    }
}
