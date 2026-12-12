---
description: "Assert in the tests of a Symfony application what auditor-bundle recorded: AuditAssertionsTrait for KernelTestCase and WebTestCase, single table inheritance, JSON deep diffs, DAMA DoctrineTestBundle."
---

# Testing

> **Assert in your tests what the audit recorded**

`DH\AuditorBundle\Test\AuditAssertionsTrait` reads the audit entries written by the code under test. It reads the
reader from `static::getContainer()`: use it in a `KernelTestCase` or a `WebTestCase`.

```php
use App\Entity\User;
use DH\AuditorBundle\Test\AuditAssertionsTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class RenameUserTest extends KernelTestCase
{
    use AuditAssertionsTrait;

    public function testRename(): void
    {
        // ... rename user 42 from "John" to "Jane" and flush

        self::assertAuditCount(1, User::class, 42, 'update');
        self::assertAuditFieldChanged(User::class, 42, 'name', 'John', 'Jane');
    }
}
```

| Method | Description |
|---|---|
| `getAuditEntries(string $entity, int\|string\|null $id = null, ?string $type = null)` | Entries of an entity, most recent first, optionally of one object and of one type (`insert`, `update`, `remove`, `associate`, `dissociate`) |
| `assertAuditCount(int $expected, string $entity, int\|string\|null $id = null, ?string $type = null)` | Number of these entries |
| `assertAuditFieldChanged(string $entity, int\|string $id, string $field, mixed $old, mixed $new)` | The most recent entry of the object that changed `$field` recorded it from `$old` to `$new` |

Both assertions take an optional last `$message` argument.

- The entries are read from the audit tables of the Doctrine provider of the container, without the role checks nor
  the `read_scope`: a test does not need a logged-in user to read them.
- With single table inheritance, only the entries of the given class are read (`Car::class` does not read the
  entries of `Bike::class`).
- The values are compared as they are stored in the diff: a `#[DiffLabel]` value is an array with `value` and
  `label`, a `#[Mask]` value is masked, a date is a string. The keys of array values are compared in any order.
- `assertAuditFieldChanged()` skips the `associate` and `dissociate` entries, which are not field changes.
- An entity that is not audited, or has no audit table, fails the assertions with a clear message.
- A JSON field whose change is recorded as a deep diff has no old and new values: `assertAuditFieldChanged()` fails
  on it. Read its entry with `getAuditEntries()` and `$entry->getDiffs()`.
- The audit entries of a flush are written when its database transaction commits: assert after the flush.

## DAMA DoctrineTestBundle

With [DAMA DoctrineTestBundle](https://github.com/dmaicher/doctrine-test-bundle), each test runs in a transaction that
is rolled back at its end and never committed. The assertions still see the entries: DAMA turns the transactions of
the application into savepoints, and the auditor middleware writes the entries when the transaction of the
application commits, before DAMA releases its savepoint. They are rolled back with the rest of the test.
