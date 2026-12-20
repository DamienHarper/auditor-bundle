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

The entries written before are not chained: the chain of a table starts with its first entry written afterwards
(`audit:verify` reports them as a notice). To chain them too, see [Adopting existing entries](#-adopting-existing-entries).

A chained table stays chained: turning `integrity` off for it is refused by `audit:schema:update` and by the schema
Doctrine builds for its migrations, since its new entries would be reported as unchained. The
[Doctrine provider page](https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/providers/doctrine/integrity#-enabling-it)
tells how to stop chaining a table.

## ✍️ Sealing on a schedule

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

## ⏰ Timestamping the checkpoints

A timestamp authority outside the application proves that each checkpoint existed at a date, whatever the clock or
the key of the application. List RFC 3161 authorities in `timestamp.authorities` (a qualified authority gives the date
a legal presumption of accuracy under eIDAS), with the root certificates their tokens are verified with:

```bash
composer require symfony/http-client psr/http-client nyholm/psr7
```

```yaml
dh_auditor:
    providers:
        doctrine:
            integrity:
                enabled: true
                signing_key: '%env(AUDITOR_SIGNING_KEY)%'
                checkpoint:
                    schedule: '*/10 * * * *'
                timestamp:
                    authorities:
                        - 'https://freetsa.org/tsr'
                        - { url: 'https://tsa.example.com/tsr', policy: '1.2.3.4', name: 'example' }
                        - { service: App\Integrity\MyTimestampAuthority }   # any TimestampAuthorityInterface
                    trusted_certificates: ['%kernel.project_dir%/config/tsa/freetsa-cacert.pem']
```

A relative certificate path (`config/tsa/freetsa-cacert.pem`, also from an environment variable) is resolved against
the project directory, as `anchor.path` is, never against the working directory of the process.

Each seal (scheduled, or `audit:checkpoint`) is then timestamped by each authority, the earlier checkpoints that one of
them missed included: an authority that is down is logged as an error and fails the run, the seal stays, the next run
tries again. A table that cannot be sealed (an adoption in progress) is logged as an error too, and its earlier
checkpoints are still timestamped and copied to `anchor.path`. The authorities given by URL are called through the `http_client` service of the application when there
is one, with a timeout of 10 seconds without data and 30 seconds per request (`TimestampHttpClient`): an authority that
never answers fails the run instead of holding it. `audit:verify` checks every token (signature, certificate chain, message imprint) and prints the date of the
latest. See [Timestamps](https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/providers/doctrine/integrity#-timestamps).

## 📌 Keeping the checkpoints elsewhere

The checkpoints are stored in the database too: someone holding the database and the signing key could delete the
last ones, then rewrite what they sealed. A copy outside of the database finds it. With `anchor.path`, the bundle
appends each checkpoint, once committed, to a file (one JSON object per line): put it on a write-once storage, or
commit it to a Git repository. `anchor.publishers` lists other services implementing
`DH\Auditor\Integrity\Anchor\CheckpointPublisherInterface` (an S3 bucket with Object Lock, a transparency log…):

```yaml
            integrity:
                anchor:
                    path: '/mnt/worm/audit-checkpoints.ndjson'
                    publishers: ['App\Integrity\S3CheckpointPublisher']
```

Create the file once, empty, when you set the copy up: a checkpoint is never appended to a file that does not exist,
so that a copy that was deleted fails the next seal instead of being started again:

```bash
touch /mnt/worm/audit-checkpoints.ndjson
php bin/console audit:verify --anchor=/mnt/worm/audit-checkpoints.ndjson
```

Every checkpoint of the copy must be in the database, unchanged. A relative `anchor.path` is resolved against the
project directory, so that the web requests, the workers and the commands write to the same file. The copy is made
before the listeners of the application (priority 1024), so that one of them that fails does not skip it (the event
cannot be stopped); its failure is thrown after them (a publisher that cannot be built only fails itself), so that it does not
skip them either. A publication that fails is logged and fails the seal; the next scheduled seal appends the
checkpoints missing from the file to it, those of the tables sealed before `anchor.path` was set included. A file
that does not exist is not written again from the database (a warning is logged). The other publishers get each checkpoint once: republish one
they missed yourself (`$publisher->publish($checkpoint)`, from `IntegrityManager::getCheckpoints()`).

A `CheckpointCreatedEvent` is dispatched on the event dispatcher of the application after each checkpoint is
committed, for any other use:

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

A publisher or a listener that fails does not undo the checkpoint: the command (or the code that made the checkpoint)
gets a `DH\Auditor\Exception\CheckpointDispatchException`, whose `$checkpoint` is the stored checkpoint, to publish
again.

## 📥 Adopting existing entries

An application that already has audit tables can chain their entries too, once `integrity` is on for them:

```bash
php bin/console audit:integrity:adopt --dry-run   # what would be chained
php bin/console audit:integrity:adopt --seal      # chain, then seal right away
```

It chains the old entries in id order, by batches (`--batch-size`) while the application keeps writing, then links
the entries chained since the activation after them. It freezes those entries as they are when it runs: a change made
before proves nothing. It is refused once a table has a checkpoint: run it right after enabling `integrity`, before the
first scheduled seal. Until it is finished, the seals, prunes and redactions of
the table are refused and `audit:verify` fails with the `adoption_in_progress` notice: if it is interrupted, run it
again, it goes on where it stopped; if it cannot finish, `--abandon` puts the old entries out of the chain again. See
[Adopting existing entries](https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/providers/doctrine/integrity#-adopting-existing-entries).

## ✅ Verifying

```bash
php bin/console audit:verify                    # every chained table, from the start
php bin/console audit:verify --from-last-seal   # only the entries written since the last seal
php bin/console audit:verify --format=json      # for monitoring
php bin/console audit:verify --no-record        # without storing a verification record
```

The command exits with 1 when something was found. It reads the entries by pages and can run while the application
writes.

The bundle can verify the chains on a schedule too, on the same schedule as the seals (`verify.schedule`; with
`anchor.path`, against the anchored copy). Each table is logged on the `auditor` channel, as an `error` with its
first violations when something was found, and a `DH\Auditor\Event\ChainVerifiedEvent` is dispatched with its
report, to alert (a listener that fails is logged and fails the run, once every table is verified). Each result is
stored as a verification record (`$event->record`, signed with `signing_key`; `verify.record: false` to skip it, as on a host that has the
verify keys but not the signing key, where a verification cannot be recorded (each run would fail, without being retried); a record that cannot be stored fails the
run), as `audit:verify` does unless given `--no-record`: the
[viewer](../viewer/index.md#-integrity) shows the last one of each table. A table that
cannot be verified (a read failed) is logged, gets a report holding an `unverifiable` violation, and fails the run. An anchored copy that cannot be read, or that does not exist although a table has checkpoints, is
an `anchor_unavailable` violation of each table verified without it (in the report of the event, and in the log):

```yaml
            integrity:
                verify:
                    schedule: '0 3 * * *'     # every night
                    from_last_seal: false     # true: only the entries written since the last seal
                    record: true              # false: store no verification record
```

```php
use DH\Auditor\Event\ChainVerifiedEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
final readonly class AlertOnViolation
{
    public function __invoke(ChainVerifiedEvent $event): void
    {
        if (!$event->report->isValid()) {
            // a message, a ticket, a page: $event->report->auditTable, ->getViolations()
        }
    }
}
```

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
- [Integrity in production](https://damienharper.github.io/auditor-docs/auditor/guides/integrity-in-production): the rollout, step by step, and the [Integrity FAQ](https://damienharper.github.io/auditor-docs/auditor/guides/integrity-faq)
- [Compliance](https://damienharper.github.io/auditor-docs/auditor/compliance): what auditor covers of the usual
  requirements (GDPR, CNIL, ANSSI, ISO 27001, PCI DSS, NIS2, DORA, eIDAS)
