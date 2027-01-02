<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Test;

use DH\Auditor\Model\Entry;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use Doctrine\ORM\Mapping\ClassMetadata;
use PHPUnit\Framework\Assert;

/**
 * Assertions on the audit entries written by the code under test, for a KernelTestCase or a WebTestCase (the trait
 * reads the reader from static::getContainer()):
 *
 *     final class UserTest extends KernelTestCase
 *     {
 *         use AuditAssertionsTrait;
 *
 *         public function testRename(): void
 *         {
 *             // ... flush a change of the name of user 42
 *
 *             self::assertAuditCount(1, User::class, 42, 'update');
 *             self::assertAuditFieldChanged(User::class, 42, 'name', 'John', 'Jane');
 *         }
 *     }
 *
 * The entries are read from the audit tables without the role checks nor the "read_scope" of the reader. With single
 * table inheritance, only the entries of the given class are read.
 */
trait AuditAssertionsTrait
{
    /**
     * Audit entries of $entity, most recent first, optionally of one object and of one type ("insert", "update",
     * "remove", "associate", "dissociate").
     *
     * @param class-string $entity
     *
     * @return list<Entry>
     */
    public static function getAuditEntries(string $entity, int|string|null $id = null, ?string $type = null): array
    {
        $reader = static::getContainer()->get(Reader::class);
        Assert::assertInstanceOf(Reader::class, $reader);

        $provider = $reader->getProvider();
        if (!$provider->hasAuditTable($entity)) {
            Assert::fail(\sprintf('"%s" is not audited, or has no audit table.', $entity));
        }

        $query = new Query(
            $reader->getEntityAuditTableName($entity),
            $provider->getStorageServiceForEntity($entity)->getEntityManager()->getConnection(),
            $provider->getAuditor()->getConfiguration()->timezone,
        );
        $query->addOrderBy(Query::CREATED_AT, 'DESC')->addOrderBy(Query::ID, 'DESC');

        if (null !== $id) {
            $query->addFilter(new SimpleFilter(Query::OBJECT_ID, (string) $id));
        }

        if (null !== $type) {
            $query->addFilter(new SimpleFilter(Query::TYPE, $type));
        }

        // the entries of the classes of a single table hierarchy share one audit table
        $metadata = $provider->getAuditingServiceForEntity($entity)->getEntityManager()->getClassMetadata($entity);
        if (ClassMetadata::INHERITANCE_TYPE_SINGLE_TABLE === $metadata->inheritanceType) {
            $query->addFilter(new SimpleFilter(Query::DISCRIMINATOR, $entity));
        }

        return array_values($query->execute());
    }

    /**
     * @param class-string $entity
     */
    public static function assertAuditCount(int $expected, string $entity, int|string|null $id = null, ?string $type = null, string $message = ''): void
    {
        Assert::assertCount($expected, self::getAuditEntries($entity, $id, $type), '' !== $message ? $message : \sprintf('%d audit entries of "%s"%s%s.', $expected, $entity, null === $id ? '' : ' #'.$id, null === $type ? '' : ' of type "'.$type.'"'));
    }

    /**
     * Asserts that the most recent audit entry of the object that changed $field recorded it from $old to $new, as
     * stored in the diff (a #[DiffLabel] value is an array with "value" and "label", a #[Mask] value is masked). The keys
     * of array values are compared in any order. A JSON field whose change was recorded as a deep diff has no old and
     * new values: read its entry with getAuditEntries(). The associate and dissociate entries are not field changes
     * and are skipped.
     *
     * @param class-string $entity
     */
    public static function assertAuditFieldChanged(string $entity, int|string $id, string $field, mixed $old, mixed $new, string $message = ''): void
    {
        foreach (self::getAuditEntries($entity, $id) as $entry) {
            // the diff of an association has no "changes": its keys (source, target...) are not fields
            if (\in_array($entry->type, [TransactionType::Associate->value, TransactionType::Dissociate->value], true)) {
                continue;
            }

            $diffs = $entry->getDiffs();
            if (!\array_key_exists($field, $diffs)) {
                continue;
            }

            if ($entry->isDeepDiff($field)) {
                Assert::fail('' !== $message ? $message : \sprintf('The last change of "%s" of "%s" #%s is a JSON deep diff, without old and new values: read it with getAuditEntries().', $field, $entity, $id));
            }

            $change = $diffs[$field];
            if (!\is_array($change) || !\array_key_exists('old', $change) || !\array_key_exists('new', $change)) {
                Assert::fail('' !== $message ? $message : \sprintf('The last change of "%s" of "%s" #%s has no old and new values.', $field, $entity, $id));
            }

            // Entry::getDiffs() sorts the keys of the array values
            Assert::assertSame(['old' => self::sortAuditValueKeys($old), 'new' => self::sortAuditValueKeys($new)], ['old' => self::sortAuditValueKeys($change['old']), 'new' => self::sortAuditValueKeys($change['new'])], '' !== $message ? $message : \sprintf('Last change of "%s" of "%s" #%s.', $field, $entity, $id));

            return;
        }

        Assert::fail('' !== $message ? $message : \sprintf('No audit entry of "%s" #%s changed "%s".', $entity, $id, $field));
    }

    /**
     * Sorts the keys of the arrays of $value, recursively.
     */
    private static function sortAuditValueKeys(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }

        ksort($value);

        return \array_map(self::sortAuditValueKeys(...), $value);
    }
}
