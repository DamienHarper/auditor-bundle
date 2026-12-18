---
description: "Make the audit tables of a Symfony application tamper-evident: hash chain, signed checkpoints sealed on a schedule, audit:verify, and GDPR erasure without breaking the chain."
---

# Integrity

> **Find out whether an audit entry was modified, deleted or inserted after it was written**

With `integrity` on, the Doctrine provider chains each entry of an audit table to the previous one by a SHA-256
hash, in the transaction that writes them, and checkpoints signed with an Ed25519 key seal the end of each chain.
`audit:verify` reads the chains back and reports what does not match. It is **off by default**: the
[Doctrine provider page](https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/providers/doctrine/integrity)
explains how it works, its cost and the database requirements (isolation level). Turn it on for the tables
whose history is evidence: see [When to use it](https://damienharper.github.io/auditor-docs/auditor/concepts/integrity#-when-to-use-it).

## 🔗 Enabling it

```bash
php bin/console audit:integrity:keygen
```

The command prints a key pair: keep the secret key in a secret of the application (an environment variable or a
[Symfony secret](https://symfony.com/doc/current/configuration/secrets.html), never a literal value in the
configuration, which would be written in the compiled container), and the public key wherever the logs are verified.

```yaml
# config/packages/dh_auditor.yaml
dh_auditor:
    providers:
        doctrine:
            entities:
                App\Entity\Invoice:
                    integrity: true             # chained
                App\Entity\Payment:
                    integrity: true
                App\Entity\Session: ~           # audited, not chained
            integrity:
                signing_key: '%env(AUDITOR_SIGNING_KEY)%'
```

`#[Auditable(integrity: true)]` on the class does the same. To chain every audited entity instead, set
`integrity.enabled: true` (or `integrity: true`), and opt an entity out with `integrity: false` in its options. Then
add the columns and tables:

```bash
php bin/console audit:schema:update --force
```

The entries written before are not chained: the chain of a table starts with its first entry written afterwards.

A chained table stays chained: turning `integrity` off for it is refused by `audit:schema:update` and by the schema
Doctrine builds for its migrations, since its new entries would be reported as unchained. The
[Doctrine provider page](https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/providers/doctrine/integrity#-enabling-it)
tells how to stop chaining a table.

## 🖋️ Sealing on a schedule

A seal is a signed checkpoint of the last entry of a table. Without seals, someone who can write to the database can
delete the last entries and rewrite the head of the chain; after a seal, they cannot do it for the sealed entries
without the signing key.

With [Symfony Scheduler](https://symfony.com/doc/current/scheduler.html), the bundle seals every chained table on a
cron schedule:

```bash
composer require symfony/scheduler symfony/messenger dragonmantank/cron-expression
```

```yaml
dh_auditor:
    providers:
        doctrine:
            integrity:
                enabled: true
                signing_key: '%env(AUDITOR_SIGNING_KEY)%'
                checkpoint:
                    schedule: '*/10 * * * *'    # every 10 minutes
```

```bash
php bin/console messenger:consume scheduler_dh_auditor_integrity
```

A table whose last entry is already sealed is left as it is; each seal is logged on the `auditor` channel, and a
table that cannot be sealed as an error (the others are still sealed), as a table whose checkpoint is stored but whose
`CheckpointCreatedEvent` listener failed. Without the scheduler, run `audit:checkpoint` from cron.

To replace the signing key, list the public key of the former one in `verify_keys`: the checkpoints it signed stay
valid.

```yaml
            integrity:
                enabled: true
                signing_key: '%env(AUDITOR_SIGNING_KEY)%'
                verify_keys: ['%env(AUDITOR_FORMER_VERIFY_KEY)%']
```

## 📤 Keeping the checkpoints elsewhere

The checkpoints are stored in the database too: someone holding the database and the signing key could rewrite
everything. A `CheckpointCreatedEvent` is dispatched on the event dispatcher of the application after each checkpoint
is committed, to keep a copy outside of it (object storage with a retention lock, a timestamping authority…):

```php
use DH\Auditor\Event\CheckpointCreatedEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
final readonly class PublishCheckpoint
{
    public function __invoke(CheckpointCreatedEvent $event): void
    {
        // $event->checkpoint: audit table, kind, entry id and hash, signature
    }
}
```

A listener that fails does not undo the checkpoint: the command (or the code that made the checkpoint) gets a
`DH\Auditor\Exception\CheckpointDispatchException`, whose `$checkpoint` is the stored checkpoint, to publish again.

## ✅ Verifying

```bash
php bin/console audit:verify                    # every chained table, from the start
php bin/console audit:verify --from-last-seal   # only the entries written since the last seal
php bin/console audit:verify --format=json      # for monitoring
```

The command exits with 1 when something was found. It reads the entries by pages and can run while the application
writes.

## 🧹 Retention and erasure

`audit:clean`, the retention policies and the [scheduled pruning](retention.md#-scheduled-pruning) delete only the
start of a chained table, and record it in a `prune` checkpoint: the chain stays verifiable.

Personal data in an entry can be erased without breaking the chain: change the entry, then record the redaction with
the provider's `IntegrityManager`. `audit:verify` then counts the entry as redacted instead of modified.

```php
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\IntegrityManager;

public function __construct(private DoctrineProvider $provider) {}

// ...
$connection->executeStatement('UPDATE invoice_audit SET blame = NULL, blame_id = NULL WHERE id = ?', [$id]);
new IntegrityManager($this->provider)->recordRedaction('invoice_audit', $id);
```

## 🚀 Next Steps

- [Configuration](../configuration/index.md#integrity): the `integrity` options
- [Retention](retention.md): pruning the audit tables
- [Compliance](https://damienharper.github.io/auditor-docs/auditor/compliance): what auditor covers of the usual
  requirements (GDPR, ISO 27001, PCI DSS, NIS2, DORA)
