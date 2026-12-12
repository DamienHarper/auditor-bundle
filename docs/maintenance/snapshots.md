---
description: "Start the history of the entities that existed before auditing was enabled, with one snapshot entry per entity written by audit:snapshot."
---

# Snapshots

When auditing is enabled on a database that already holds data, the existing entities have no history: their first
entry is their next change, which shows a new value without the old one. `audit:snapshot` writes, for each existing
entity, an `insert` entry flagged as a snapshot, which records its state at that time.

## 📸 Snapshotting

```bash
bin/console audit:snapshot --all --dry-run           # count what would be written
bin/console audit:snapshot --all                     # every audited entity
bin/console audit:snapshot 'App\Entity\Post'         # some entities
bin/console audit:snapshot --all --batch-size=2000   # entities per database transaction (500 by default)
```

Entities that already have an audit history are skipped, unless `--force` is given: running the command twice
writes nothing the second time. See the [reference of the command](https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/commands#-auditsnapshot).

## 👁️ Reading snapshots

The viewer tells snapshots from creations (a `SNAPSHOT` badge on the compare page). In code,
`$entry->isSnapshot()` tells them apart:

```php
if ('insert' === $entry->type && $entry->isSnapshot()) {
    // state of the entity when auditing started, not its creation
}
```

## 🚀 Next Steps

- [Retention](retention.md)
- [Export](export.md)
