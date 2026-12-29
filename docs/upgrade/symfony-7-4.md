---
description: "Upgrade auditor-bundle from 6.x directly to 8.x on Symfony 7.4 (LTS): prepare Doctrine on 6.x, replace the attributes, update the packages, migrate the audit tables; and which path to take from 4.x, 5.x or 7.x."
since: "8.5"
---

# From 6.x on Symfony 7.4 (LTS)

> **Upgrade from auditor-bundle 6.x to 8.x without moving the application to Symfony 8**

auditor-bundle 8.5 supports Symfony 7.4 (LTS), as 6.x does. 7.x needs Symfony 8: skip it, and upgrade directly from 6.x
to 8.x. The audit entries written by 6.x are kept and converted.

## 🧭 Which path is yours?

| You have | Upgrade to | How |
|----------|------------|-----|
| 6.x on Symfony 7.4 | 8.x on Symfony 7.4 | This page |
| 6.x on Symfony 8 | 8.x on Symfony 8.1 or later | Update Symfony 8.0 to a supported version (8.1 or later) first if needed. Then this page, which applies as is |
| 6.x on Symfony 5.4 or 6.4 | 8.x on Symfony 7.4 | Update the application to Symfony 7.4 first: 6.x supports it. Then this page |
| 4.x or 5.x | 8.x on Symfony 7.4 | Go to 6.x first ([auditor-bundle 6.x](https://damienharper.github.io/auditor-docs/auditor-bundle/6.x/upgrading) and [auditor 3.x](https://damienharper.github.io/auditor-docs/auditor/3.x/upgrading) notes): annotations become attributes there. Then this page |
| 7.x (Symfony 8) | 8.x on Symfony 8.1 or later | [Upgrading to 8.0](v8.md) |

## ✨ What you get

On Symfony 7.4, 8.x has the same features as on Symfony 8: nothing is left out or replaced. Compared to 6.x:

- the [viewer](../viewer/index.md) tells each action as a sentence, shows the history of an object, of a user, compares
  two revisions, and can be shown in [EasyAdmin](../viewer/easyadmin.md);
- [export](../maintenance/export.md), scheduled [retention](../maintenance/retention.md),
  [snapshots](../maintenance/snapshots.md) and [verifiable integrity](../maintenance/integrity.md);
- masked fields, readable labels in the diffs, histories across entities, an [MCP server](../mcp/index.md);
- a [diagnosis](../troubleshooting.md) of what is not audited, and why: a command, and a panel of the Symfony profiler;
- the changes made by [AI agents](../customization/blame-context.md#-ai-agents) attributed to them, and whole actions
  [reverted](../viewer/index.md#-reverting-an-action);
- on demand, the [direct queries](../configuration/index.md#direct_queries-direct_queries_max_rows-direct_queries_unsupported)
  audited too: DQL `UPDATE` and `DELETE`, and SQL run outside of a flush;
- inserts by batch, when a flush changes many entities;
- fixes: 6.x is no longer maintained.

## 1️⃣ Prepare the application, still on 6.x

8.x needs PHP 8.4, DBAL 4.6, ORM 3.7 and DoctrineBundle 3. The latest 6.x runs on them too: make this move first, and
deploy it, so that a problem comes either from Doctrine or from auditor, never from both.

```bash
composer require damienharper/auditor-bundle:^6.3 doctrine/doctrine-bundle:^3.0 doctrine/orm:^3.7 doctrine/dbal:^4.6 -W
```

DoctrineBundle 3 refuses options that the recipe of DoctrineBundle 2 wrote in `config/packages/doctrine.yaml`: remove
the ones it names (`use_savepoints`, `auto_generate_proxy_classes`, `enable_lazy_ghost_objects`,
`report_fields_where_declared`…). See
[its upgrade notes](https://github.com/doctrine/DoctrineBundle/blob/3.5.x/UPGRADE-3.0.md).

Then bring the audit tables to the last schema of 6.x:

```bash
bin/console audit:schema:update --force
```

## 2️⃣ Change the code

In a branch, update the packages. `-W` is needed: `damienharper/auditor` changes its major version too.

```bash
composer require damienharper/auditor-bundle:^8.5 -W
```

If your `composer.json` also requires `damienharper/auditor`, remove that line or set it to `^5.4` first.

**Replace the attributes.** Their classes moved to `DH\Auditor\Attribute`:

```bash
# GNU sed; on macOS, sed -i '' -E
grep -rlE 'DH\\Auditor\\Provider\\Doctrine\\Auditing\\Annotation' src \
  | xargs sed -i -E 's/DH\\Auditor\\Provider\\Doctrine\\Auditing\\Annotation/DH\\Auditor\\Attribute/g'
```

This rewrites both `use …\Annotation as Audit;` and `use …\Annotation\Auditable;`.

> [!CAUTION]
> PHP ignores an attribute whose class does not exist. An entity left with the former `#[Auditable]` is no longer audited,
> and a field left with the former `#[Ignore]` is audited: no error tells you at runtime. `audit:schema:migrate` refuses to
> start while it finds such an entity, and `audit:schema:update` warns about it.

**Know what behaves differently**, even without any change in your code:

- An audit entry that cannot be written now makes the flush fail, and the transaction is rolled back. 6.x lost the entry
  without a word ([auditor 5.0](https://github.com/DamienHarper/auditor/blob/master/docs/upgrade/v5.md#changed-an-audit-entry-that-no-storage-provider-could-persist-now-throws)).
- The changes made by a console command are recorded under the name of the command (`app:import-users`), not under the id
  `command`. Existing entries keep the former id.

**Then apply what concerns your code.** These are the common cases, the complete lists are in the guides to
[7.0](v7.md#-breaking-changes) and [8.0](v8.md):

| If your application… | Change |
|---|---|
| reads `Entry` objects (`$entry->getId()`, `getUsername()`…) | Properties replace the getters: [auditor 4.x](https://github.com/DamienHarper/auditor/blob/master/docs/upgrade/v4.md#-model-changes) |
| reads `getTransactionHash()` | `$entry->transactionId`: [schema v2](v8.md#-breaking-changes-schema-v2) |
| links to the viewer (route names, parameters) | [7.0, bundle changes](v7.md) |
| overrides templates of the viewer | Rewrite them from the ones of 8.x |
| has its own user, security or role provider | [Customization](../customization/index.md) |
| queries the audit tables in SQL | The columns changed: [auditor-doctrine-provider 2.0](https://github.com/DamienHarper/auditor-doctrine-provider/blob/main/docs/upgrade/v2.md) |
| audits data that is not UTF-8 (legacy encodings, binary strings) | Set `utf8_convert: true` under `providers.doctrine`: 6.x always converted, 8.x does not by default ([7.0](v7.md#utf8_convert-is-now-opt-in)) |

Otherwise, `dh_auditor.yaml` needs no change.

## 3️⃣ Migrate the audit tables

Follow the [upgrade steps of 8.0](v8.md#-upgrade-steps): back up, rehearse on a copy, stop the writes, deploy the code,
then:

```bash
bin/console audit:schema:migrate --force --convert-all
bin/console audit:schema:update --force
bin/console assets:install
```

`audit:schema:migrate` converts the tables of 6.x directly. Measured on MySQL 8 with a table of 300,000 entries: 48
seconds, then 8 for `audit:schema:update`. The table grew by 18 % (155 MB to 183 MB, indexes included).

> [!WARNING]
> There is no way back to 6.x once the tables are migrated, other than the backup.

## 4️⃣ Check

- `audit:schema:migrate` answers "All audit tables are already at schema version 2", without a list of tables left out.
- `audit:schema:update --dump-sql` answers "Nothing to update".
- `audit:doctor` reports no error, and `audit:doctor 'App\Entity\Post'` lists the fields you expect: see
  [Troubleshooting](../troubleshooting.md).
- Change an entity, and see the action in the viewer.

## ⚡ Performance

Same application and same database for both versions, PHP 8.4, ORM 3.8, medians of 5 interleaved runs. Time added by the
audit, per entity:

| | 6.3.2 | 8.5 |
|---|---|---|
| Flush of 500 new entities, MySQL 8 | 0.54 ms | 0.08 ms |
| Flush of 500 new entities, PostgreSQL 17 | 0.89 ms | 0.10 ms |
| Flush of one new entity, MySQL 8 | 1.0 ms | 0.5 ms |
| Flush of one new entity, PostgreSQL 17 | 1.3 ms | 0.7 ms |
| Flush of one changed entity, MySQL 8 | 1.2 ms | 0.8 ms |
| Flush of one changed entity, PostgreSQL 17 | 1.4 ms | 0.5 ms |

The databases ran with relaxed durability settings, to measure the code and not the disk. The figures of a single flush
vary by a few tenths of a millisecond from one run to the next. Symfony 7.4 and Symfony 8.2 gave the same results.

Reading a page of 50 entries with the `Reader` takes as long as in 6.x on MySQL, and slightly longer on PostgreSQL (1.8 ms
instead of 1.5 ms).

The pages of the viewer do more than in 6.x, and cost more. With 300,000 entries on MySQL:

| | 6.3.2 | 8.5 |
|---|---|---|
| Entries of an entity | 0.06 s | 0.10 to 0.13 s |
| History of an object | 0.03 s | 0.05 s |
| Overview | 0.04 s | 0.9 s the first time, then 0.03 s |

The counts and the activity graph of the overview are [cached](../viewer/index.md#-cache).
