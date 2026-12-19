---
description: "Keep the audit tables of a Symfony application small: clean old entries with audit:clean, set retention policies per entity, and prune on a schedule with Symfony Scheduler."
---

# Retention

Audit tables only grow. auditor never deletes an entry by itself: you choose how long entries are kept, per entity
or for all, and run the cleaning by hand or on a schedule.

## 🧹 Cleaning by hand

`audit:clean` deletes the entries older than a retention period (an ISO 8601 duration, `P12M` by default):

```bash
bin/console audit:clean P6M --dry-run --dump-sql   # show the SQL without running it
bin/console audit:clean P6M                # asks for confirmation
bin/console audit:clean P6M --no-confirm   # in a script
bin/console audit:clean --date=2026-01-01  # before a date
bin/console audit:clean -x 'App\Entity\Payment'   # every entity but one
```

Every option, the output and the exit codes are in the
[reference of the command](https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/commands#-auditclean).

## 📜 Retention policies

An entity can have its own policy, from its attribute or from the configuration (the configuration wins, key by key):

```php
use DH\Auditor\Attribute\Auditable;

#[Auditable(maxAge: 'P7Y')]          // legal retention of payments
class Payment {}

#[Auditable(maxEntries: 10_000)]     // only the 10,000 most recent entries
class Session {}
```

```yaml
# config/packages/dh_auditor.yaml
dh_auditor:
    providers:
        doctrine:
            entities:
                App\Entity\Payment:
                    retention:
                        max_age: 'P7Y'
```

`max_age` replaces the period given to `audit:clean` for that entity; `max_entries` applies on top of the age
rule. See [Configuration](../configuration/index.md#retention) for the rules, and
[Attributes](../configuration/attributes.md) for `#[Auditable]`.

## ⏰ Scheduled pruning

With [Symfony Scheduler](https://symfony.com/doc/current/scheduler.html), the bundle prunes on a cron schedule:

```bash
composer require symfony/scheduler symfony/messenger dragonmantank/cron-expression
```

```yaml
dh_auditor:
    providers:
        doctrine:
            retention:
                schedule: '0 3 * * *'      # every day at 3 AM
                default_max_age: 'P2Y'     # optional: entities without a max_age policy
```

```bash
bin/console messenger:consume scheduler_dh_auditor_retention
```

A scheduled run only applies **explicit** policies: an entity without a policy is left untouched, unless
`default_max_age` is set. Every policy is checked before anything is deleted, and a run is skipped while
`audit:clean` runs on the same host. Each pruned entity is logged on the `auditor` channel; an entity that cannot be
pruned (a chained table being adopted, an unreachable database) is logged as an error and does not stop the others,
and the run then fails with its error, so that Messenger reports it. A chained table whose `prune` checkpoint is
stored but cannot be published (the anchored copy, or a listener of `CheckpointCreatedEvent`, fails) is pruned all the
same: it is logged as an error with its statements, and the run fails too.

> [!WARNING]
> Deleted entries are gone: the history of the objects starts after them. To keep a starting point, see
> [Snapshots](snapshots.md).

On a chained audit table (see [Integrity](integrity.md)), only the start of the table is deleted, up to the first entry
kept, and the deletion is recorded in a `prune` checkpoint (signed when a signing key is set). While an
[adoption](integrity.md#-adopting-existing-entries) of the table is in progress, its pruning is refused, `audit:clean --dry-run` too: the other
tables are pruned.

## 🚀 Next Steps

- [Snapshots](snapshots.md): record the state of existing objects
- [Export](export.md): archive the entries before cleaning them
- [Integrity](integrity.md): make the audit tables tamper-evident
