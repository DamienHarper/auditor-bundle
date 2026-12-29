---
description: Reference of every dh_auditor option in Symfony, from global providers to Doctrine ORM provider options, entities, viewer, retention and logging.
---

# Configuration Reference

> **All configuration options available in auditor-bundle**

This section covers all configuration options for auditor-bundle.

## 📁 Configuration File

All configuration is done in `config/packages/dh_auditor.yaml`.

## 🔍 Quick Reference

```yaml
dh_auditor:
    enabled: true                           # Enable/disable auditing globally
    timezone: 'UTC'                         # Timezone for audit timestamps
    user_provider: 'dh_auditor.user_provider'
    security_provider: 'dh_auditor.security_provider'
    anonymize_ip: false                     # Store 192.168.1.0 for 192.168.1.42
    role_checker: 'dh_auditor.role_checker'
    extra_data_provider: ~                  # Service adding extra data to audit entries (opt-in)
    mcp: false                              # Read-only MCP server (needs damienharper/auditor-mcp), see MCP Server

    providers:
        doctrine:
            table_prefix: ''
            table_suffix: '_audit'
            ignored_columns: []
            ignored_columns_resolver: ~     # Service returning the properties to ignore for an object
            root_resolver: ~                # Service returning extra audit roots of an object
            entity_label_resolver: ~        # Service building the label of an entity written in the diffs
            read_scope: ~                   # Service restricting every query the reader creates
            entities: []
            storage_services: ['@doctrine.orm.default_entity_manager']
            auditing_services: ['@doctrine.orm.default_entity_manager']
            storage_mapper: ~
            utf8_convert: false             # Re-enable legacy UTF-8 conversion (opt-in)
            full_snapshot_on_remove: false  # Record every audited field of removed entities (opt-in)
            batch_size: auto                # Multi-row INSERTs for audit entries ('auto', 0: one INSERT per entry, or a size)
            compression: false              # Compress diffs/extra_data columns (MariaDB only)
            mask_secret: ~                  # Secret of the #[Mask(strategy: MaskStrategy::KeyedHash)] fields (32 bytes min.)
            skip_disabled_entities: false   # No audit table for entities disabled by their configuration
            direct_queries: ignore          # UPDATE/DELETE/INSERT run outside of a flush: ignore, warn or audit (opt-in)
            direct_queries_max_rows: 1000   # With audit: a statement changing more rows cannot be audited
            direct_queries_unsupported: throw # With audit: refuse (throw) or run unaudited (log) what cannot be audited
            viewer: false
            retention:
                schedule: ~                 # Cron expression for scheduled pruning (opt-in)
                default_max_age: ~          # Max age for entities without a policy (scheduled pruning only)
            integrity:
                enabled: false              # Chain the audit entries of every entity (hash chain, opt-in)
                signing_key: ~              # Ed25519 secret key signing the checkpoints (audit:integrity:keygen)
                verify_keys: []             # Former public keys still accepted when verifying
                checkpoint:
                    schedule: ~             # Cron expression for scheduled seals (opt-in)
                timestamp:
                    authorities: []         # RFC 3161 authorities timestamping the checkpoints (URLs or services)
                    trusted_certificates: [] # Root certificates (PEM files) the timestamps are verified with
                    untrusted_certificates: [] # Intermediate certificates the timestamps do not include
                anchor:
                    path: ~                 # File the checkpoints are copied to (one JSON object per line)
                    publishers: []          # Other CheckpointPublisherInterface services
                verify:
                    schedule: ~             # Cron expression for scheduled verifications (opt-in)
                    from_last_seal: false   # Verify only the entries written since the last seal
                    record: true            # Store a verification record of each table
```

## ⚙️ Global Options

### enabled

| Type   | Default | Description                   |
|--------|---------|-------------------------------|
| `bool` | `true`  | Enable or disable all auditing |

```yaml
dh_auditor:
    enabled: true
```

When `false`, no changes are audited until re-enabled at runtime.

### timezone

| Type     | Default | Description                   |
|----------|---------|-------------------------------|
| `string` | `'UTC'` | Timezone for audit timestamps |

```yaml
dh_auditor:
    timezone: 'Europe/Paris'
```

### user_provider

| Type     | Default                      | Description                  |
|----------|------------------------------|------------------------------|
| `string` | `'dh_auditor.user_provider'` | Service ID for user provider |

```yaml
dh_auditor:
    user_provider: 'App\Audit\CustomUserProvider'
```

> [!TIP]
> See [User Provider Customization](../customization/user-provider.md) for creating custom providers.

### security_provider

| Type     | Default                          | Description                      |
|----------|----------------------------------|----------------------------------|
| `string` | `'dh_auditor.security_provider'` | Service ID for security provider |

```yaml
dh_auditor:
    security_provider: 'App\Audit\CustomSecurityProvider'
```

> [!TIP]
> See [Security Provider Customization](../customization/security-provider.md) for creating custom providers.

### anonymize_ip

| Type   | Default | Description                                               |
|--------|---------|-----------------------------------------------------------|
| `bool` | `false` | Anonymize the client IP recorded by the security provider |

The client IP returned by the security provider, built-in or custom, is then recorded through `IpUtils::anonymize()`:
the last byte of an IPv4 address and the last 8 bytes of an IPv6 address are set to zero (`192.168.1.42` is stored as `192.168.1.0`); an
IPv4-mapped IPv6 address is treated as IPv4 (`::ffff:192.168.1.42` is stored as `::ffff:192.168.1.0`). A client address
that is not an IP (`unix:` behind a socket) is recorded as it is. The IP addresses recorded before are left as they
are.

```yaml
dh_auditor:
    anonymize_ip: true
```

### role_checker

| Type     | Default                     | Description                 |
|----------|-----------------------------|-----------------------------|
| `string` | `'dh_auditor.role_checker'` | Service ID for role checker |

```yaml
dh_auditor:
    role_checker: 'App\Audit\CustomRoleChecker'
```

> [!TIP]
> See [Role Checker Customization](../customization/role-checker.md) for creating custom checkers.

### extra_data_provider

| Type             | Default | Description                                              |
|------------------|---------|----------------------------------------------------------|
| `string\|null`   | `null`  | Service ID of a callable adding extra data to every entry |

```yaml
dh_auditor:
    extra_data_provider: dh_auditor.extra_data_provider   # the route name, during an HTTP request
```

> [!TIP]
> See [Extra Data](../customization/extra-data.md) for the built-in provider and custom ones.

### mcp

Read-only MCP server of the audit log, for AI assistants: the `audit:mcp` command and, with `mcp.http`, an HTTP
endpoint. Disabled by default; it needs `damienharper/auditor-mcp`. See [MCP Server](../mcp/index.md) for its options.

```yaml
dh_auditor:
    mcp:
        enabled: true
        expose_ip: false
        redacted_fields: [email]
        http:
            enabled: true
            required_role: ROLE_AUDITOR
```

## 🗄️ Doctrine Provider Options

All options under `providers.doctrine`:

### table_prefix / table_suffix

| Option         | Type     | Default    | Description                  |
|----------------|----------|------------|------------------------------|
| `table_prefix` | `string` | `''`       | Prefix for audit table names |
| `table_suffix` | `string` | `'_audit'` | Suffix for audit table names |

```yaml
dh_auditor:
    providers:
        doctrine:
            table_prefix: 'audit_'
            table_suffix: ''
```

Example: Entity table `users` → Audit table `audit_users`

### ignored_columns

| Type    | Default | Description                                    |
|---------|---------|------------------------------------------------|
| `array` | `[]`    | Properties to ignore globally across all entities |

```yaml
dh_auditor:
    providers:
        doctrine:
            ignored_columns:
                - createdAt
                - updatedAt
                - password
```

### ignored_columns_resolver

| Type      | Default | Description                                                           |
|-----------|---------|-----------------------------------------------------------------------|
| `?string` | `~`     | Service ID of a callable returning the properties to ignore for a given entity object |

`ignored_columns` and the entity options apply to every object of an entity class. To decide per object, implement
`IgnoredColumnsResolverInterface` (or any invokable service) and reference the service:

```php
namespace App\Audit;

use App\Entity\Document;
use DH\Auditor\Provider\Doctrine\Auditing\IgnoredColumnsResolverInterface;

final class DocumentIgnoredColumnsResolver implements IgnoredColumnsResolverInterface
{
    public function __invoke(object $entity): array
    {
        return $entity instanceof Document && $entity->isDraft() ? ['content'] : [];
    }
}
```

```yaml
dh_auditor:
    providers:
        doctrine:
            ignored_columns_resolver: App\Audit\DocumentIgnoredColumnsResolver
```

The resolver is called for every audited entity object on each flush, so keep it cheap. It can only ignore more
properties: it never audits a property ignored by the configuration or left out of `audited_columns`.

### root_resolver, entity_label_resolver, read_scope

| Option | Type | Default | Description |
|---|---|---|---|
| `root_resolver` | `?string` | `~` | Service ID of a callable returning extra audit roots of an entity object |
| `entity_label_resolver` | `?string` | `~` | Service ID of an `EntityLabelResolverInterface`: label of an entity in the diffs |
| `read_scope` | `?string` | `~` | Service ID of a callable `(Query, string $entity): void` applied to every query of the reader |

See [Histories](../customization/histories.md).

### entities

| Type    | Default | Description                   |
|---------|---------|-------------------------------|
| `array` | `[]`    | Entities to audit and options |

```yaml
dh_auditor:
    providers:
        doctrine:
            entities:
                # Simple: all defaults
                App\Entity\User: ~
                
                # With options
                App\Entity\Post:
                    enabled: true
                    ignored_columns:
                        - viewCount
                    roles:
                        view:
                            - ROLE_ADMIN

                # Only audit a few properties (allowlist)
                App\Entity\Order:
                    audited_columns: [status, total, customer]

                # Entries belonging to the history of another entity
                App\Entity\PropertyFeature:
                    roots: [property]

                # With a retention policy
                App\Entity\Payment:
                    retention:
                        max_age: 'P7Y'      # ISO 8601 duration
                        max_entries: ~      # keep the N most recent entries

                # Chained even when "integrity" is off for the provider
                App\Entity\Invoice:
                    integrity: true

                # Its direct queries audited, whatever "direct_queries" says
                App\Entity\Price:
                    direct_queries: audit
```

**Entity options:**

| Option                  | Type      | Default | Description                                            |
|-------------------------|-----------|---------|--------------------------------------------------------|
| `enabled`               | `bool`    | `true`  | Enable/disable auditing for entity                     |
| `ignored_columns`       | `array`   | `[]`    | Properties to ignore for this entity                   |
| `audited_columns`       | `?array`  | `~`     | Allowlist: only these properties are audited (`~`: all) |
| `roles.view`            | `array`   | `[]`    | Roles required to view audits                          |
| `retention.max_age`     | `?string` | `~`     | Entries older than this ISO 8601 duration are pruned   |
| `retention.max_entries` | `?int`    | `~`     | Only the N most recent entries are kept                |
| `roots`                 | `array`   | `[]`    | Audit root paths, merged with `#[AuditRoot]` (see [Histories](../customization/histories.md)) |
| `integrity`             | `?bool`   | `~`     | Chain the entries of this entity (`~`: `#[Auditable(integrity:)]`, then the [`integrity`](#integrity) block) |
| `direct_queries`        | `?string` | `~`     | `ignore`, `warn` or `audit` for the direct queries on its table (`~`: `#[Auditable(directQueries:)]`, then the [`direct_queries`](#direct_queries-direct_queries_max_rows-direct_queries_unsupported) option) |

**Audited properties.** A property is audited when it is not in the global `ignored_columns`, not in the entity
`ignored_columns` nor marked with `#[Ignore]`, listed in `audited_columns` (when set) and not returned by the
`ignored_columns_resolver` for that object. Ignoring always wins over the allowlist.

- With `audited_columns`, an update that only changes other properties writes no audit entry; inserts and removals
  are still audited. `audited_columns: []` only records inserts and removals.
- These options apply to fields and to-one associations (the diffs), not to to-many associations
  (`associate` / `dissociate` entries).
- `ignored_columns` and `audited_columns` must be lists of property names (checked when the container is built).

**Retention policies** are applied by `audit:clean` (and by scheduled pruning when enabled):

- `max_age` replaces the global `audit:clean` cutoff for this entity; `max_entries` applies on top of the age rule.
- Values are validated when the container is built: `max_age` must be an ISO 8601 duration greater than zero
  (`P30D`, `P1Y`…), `max_entries` a positive integer, and only these two keys are allowed.
- They override the `#[Auditable(maxAge: ..., maxEntries: ...)]` values key by key: setting only `max_age` keeps the
  attribute `maxEntries`, and `max_age: ~` explicitly disables the attribute `maxAge` (e.g. per environment).
- Without any `retention` option nor attribute value, nothing changes: the entity follows the global `audit:clean`
  cutoff, as before.

### storage_services

| Type    | Default                                   | Description                  |
|---------|-------------------------------------------|------------------------------|
| `array` | `['@doctrine.orm.default_entity_manager']` | Entity managers for storage |

```yaml
dh_auditor:
    providers:
        doctrine:
            storage_services:
                - '@doctrine.orm.default_entity_manager'
                - '@doctrine.orm.audit_entity_manager'
```

> [!NOTE]
> See [Multi-Database Setup](storage.md) for details on using multiple storage services.

### auditing_services

| Type    | Default                                   | Description                 |
|---------|-------------------------------------------|-----------------------------|
| `array` | `['@doctrine.orm.default_entity_manager']` | Entity managers to monitor |

```yaml
dh_auditor:
    providers:
        doctrine:
            auditing_services:
                - '@doctrine.orm.default_entity_manager'
                - '@doctrine.orm.secondary_entity_manager'
```

### storage_mapper

| Type            | Default | Description                              |
|-----------------|---------|------------------------------------------|
| `string\|null`  | `null`  | Class name of an invokable class (constructor without arguments) routing audits to storage services; it is not a service ID |

Required when using multiple storage services.

```yaml
dh_auditor:
    providers:
        doctrine:
            storage_mapper: 'App\Audit\StorageMapper'
```

> [!NOTE]
> See [Multi-Database Setup](storage.md) for details.

### utf8_convert

| Type   | Default | Description                                   |
|--------|---------|-----------------------------------------------|
| `bool` | `false` | Re-enable the legacy UTF-8 conversion pass    |

```yaml
dh_auditor:
    providers:
        doctrine:
            utf8_convert: false
```

In auditor 3.x, every audit entry value was passed through `mb_convert_encoding()` automatically. In auditor 4.0+ this implicit conversion is **disabled by default** because DBAL 4 enforces UTF-8 connections on PHP 8.4+, making the conversion a no-op for virtually all modern applications.

If your application reads data from legacy non-UTF-8 sources, you can re-enable the conversion explicitly:

```yaml
dh_auditor:
    providers:
        doctrine:
            utf8_convert: true
```

> [!NOTE]
> Enabling this option has a small performance cost as every stored value is passed through `mb_convert_encoding()`. Leave it disabled unless you know your data sources may produce non-UTF-8 strings.

### full_snapshot_on_remove

| Type   | Default | Description                                                    |
|--------|---------|----------------------------------------------------------------|
| `bool` | `false` | Record the last value of every audited field of a removed entity |

By default, a `remove` entry only identifies the deleted entity (`getDiffSource()`), with empty changes. With this
option, it also records every audited field as `old`, with `new` set to `null`: the viewer then shows the last state
of the deleted object. Remove entries get larger.

```yaml
dh_auditor:
    providers:
        doctrine:
            full_snapshot_on_remove: true
```

### batch_size

| Type                     | Default  | Description                                                      |
|--------------------------|----------|------------------------------------------------------------------|
| `'auto'` or `int` (≥ 0)  | `'auto'` | Write the audit entries of a transaction with multi-row `INSERT`s |

With `auto`, the audit entries of the database transaction being committed are buffered and written by 500 with
multi-row `INSERT`s, right before the `COMMIT`, unless something could read the `id` of an entry: a `LifecycleEvent`
listener that runs after the auditor's subscriber (priority below `AuditEventSubscriber::PRIORITY`), or a storage
provider registered after the Doctrine one. They are then written one `INSERT` each, as with `0`. A positive value
buffers by that number, whatever reads the entries; the `LifecycleEvent` payload of a buffered entry has no `id`. See
the provider's [Batch INSERT](https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/providers/doctrine/configuration#-batch-insert)
documentation for the trade-offs.

```yaml
dh_auditor:
    providers:
        doctrine:
            batch_size: 0      # one INSERT per audit entry, always
```

> [!TIP]
> Buffering makes flushes of hundreds of entities 10 to 18 % faster on SQLite, 19 to 51 % on MySQL and 44 to 67 % on
> PostgreSQL (see the provider's
> [Performance](https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/providers/doctrine/performance)
> page). Until 8.1 (provider 2.1), the default was `0`.

### compression

| Type   | Default | Description                                                         |
|--------|---------|---------------------------------------------------------------------|
| `bool` | `false` | Store the `diffs` and `extra_data` columns compressed (MariaDB only) |

```yaml
dh_auditor:
    providers:
        doctrine:
            compression: true
```

On MySQL and MariaDB, audit tables can become the largest tables of a database, almost entirely because of the
`diffs` column. On **MariaDB**, this option declares `diffs` and `extra_data` as compressed columns
(`JSON COMPRESSED`): MariaDB compresses and decompresses them transparently, so the viewer, the `Reader`, `JsonFilter`
and JSON functions in SQL keep working unchanged.

Compression trades CPU for disk space and I/O: reading a large history that is already in memory gets slower (every
value is decompressed, about twice as slow for an entity with ~500 changes), while reads hitting the disk and writes
get faster since there is much less data to move.

The option has no effect on other platforms:

- **PostgreSQL** already compresses large `JSONB` values automatically (TOAST);
- **MySQL** has no column compression. If disk space matters more than speed, InnoDB page compression can be enabled
  manually on audit tables (`ALTER TABLE ... COMPRESSION='zlib'` followed by `OPTIMIZE TABLE`);
- **SQLite** has no compression.

New audit tables are created compressed. **Existing audit tables must be converted** by running:

```bash
# Preview, then apply
bin/console audit:schema:update --dump-sql
bin/console audit:schema:update --force
```

If you manage your schema with Doctrine Migrations, copy the SQL shown by `audit:schema:update --dump-sql` into a
migration: `doctrine:migrations:diff` does not detect the compression of existing columns (and never reports a
difference for compressed columns either). Converting rewrites the audit tables and compresses existing entries, which
can take a while on large tables. Before MariaDB 11.2, writes to the audit tables are locked during the rewrite, so
audited flushes wait for it; since MariaDB 11.2, the rewrite runs online by default (`ALGORITHM=COPY, LOCK=NONE`). Setting the option back to `false` and running `audit:schema:update` again restores
uncompressed columns without losing data.

> [!NOTE]
> See the [DoctrineProvider configuration](https://github.com/DamienHarper/auditor-doctrine-provider/blob/main/docs/providers/doctrine/configuration.md)
> for details.

### mask_secret

| Type             | Default | Description                                                              |
|------------------|---------|--------------------------------------------------------------------------|
| `string \| null` | `null`  | Secret of the `#[Mask(strategy: MaskStrategy::KeyedHash)]` fields, at least 32 bytes |

Keys the HMAC-SHA256 stored instead of the value of a field marked with `#[Mask(strategy: MaskStrategy::KeyedHash)]` (see
[Attributes](attributes.md#-mask)). A flush that writes a keyed hash without it throws.

```yaml
dh_auditor:
    providers:
        doctrine:
            mask_secret: '%env(AUDIT_MASK_SECRET)%'
```

Changing the secret changes the hashes recorded from then on: the entries recorded before can no longer be matched
with the new ones.

### skip_disabled_entities

| Type   | Default | Description                                                                  |
|--------|---------|------------------------------------------------------------------------------|
| `bool` | `false` | No audit table for entities disabled by their configuration (`enabled: false`) |

```yaml
dh_auditor:
    providers:
        doctrine:
            skip_disabled_entities: true
```

An entity disabled by its configuration (`#[Auditable(enabled: false)]` or `enabled: false` under `entities`) is not
audited, but it still gets an audit table by default, so that auditing can be enabled for it at runtime with
`enableAuditFor()`. If you never do that (e.g. a linter requires `#[Auditable]` on every entity and some are never
meant to be audited), this option leaves such entities without an audit table:

- `audit:schema:update`, `doctrine:schema:update` and `doctrine:migrations:diff` all skip them;
- `enableAuditFor()` throws a `LogicException` for them, instead of a flush failing later on a missing table;
- the viewer and the `Reader` leave them out.

Existing audit tables of these entities are not dropped. See the
[DoctrineProvider configuration](https://github.com/DamienHarper/auditor-doctrine-provider/blob/main/docs/providers/doctrine/configuration.md)
for details.

### direct_queries, direct_queries_max_rows, direct_queries_unsupported

| Option                       | Type                          | Default    | Description                                                                 |
|------------------------------|-------------------------------|------------|-----------------------------------------------------------------------------|
| `direct_queries`             | `ignore`, `warn` or `audit`   | `ignore`   | What to do with the `UPDATE`, `DELETE` and `INSERT` statements run outside of a flush |
| `direct_queries_max_rows`    | `int` (≥ 1)                   | `1000`     | With `audit`: a statement that changes more rows cannot be audited          |
| `direct_queries_unsupported` | `throw` or `log`              | `throw`    | With `audit`: what to do with a statement that cannot be audited            |

A flush is audited; an `UPDATE`, a `DELETE` or an `INSERT` run another way on the table of an audited entity (a DQL
`UPDATE`/`DELETE`, `Connection::executeStatement()`, raw SQL) is not, by default. These options make the provider
look at those statements:

- `warn` logs a `warning` on the `auditor` channel once each of them has run, when it changed rows, naming the table,
  the entities, the number of rows and the SQL (its literals replaced with `?`);
- `audit` audits the rows they change: they are read before the statement (locked with `FOR UPDATE`) and after it
  (the rows of an `INSERT` through a `RETURNING *` added to it, or by their generated identifiers on MySQL), and
  written as the `update`, `remove` and `insert` entries a flush would write, in the same transaction, marked
  `"direct": true` (`Entry::isDirect()`). A statement that cannot be audited (more rows than
  `direct_queries_max_rows`, class table inheritance, composite identifier, multi-table statement, CTE, `TRUNCATE`,
  upserts, an `INSERT` whose rows cannot be read back on MySQL…)
  is refused before it runs (`UnauditableQueryException`) with `throw`, or runs without audit with `log` (a `warning`
  when it changed rows).

An entity can set its own mode, whatever this option: its `direct_queries` option (see [entities](#entities)) or
`#[Auditable(directQueries: 'audit')]`, the configuration winning. Leave `direct_queries` to `ignore` and set `audit`
on the one entity a bulk statement changes: only the statements on its table are audited. A table shared by several
entities (single table inheritance) takes the strongest of their modes.

```yaml
dh_auditor:
    providers:
        doctrine:
            direct_queries: audit
            direct_queries_max_rows: 5000
```

The bundle builds the provider at the first statement that may be an `UPDATE` or a `DELETE` when nothing built it
before (a request that only runs SQL), so that the statement is seen; with `ignore` for the provider and every entity,
nothing more is looked at once it is built. In the viewer, the actions of such statements
carry an `SQL` badge, and their phrase, in text (the revisions list, the MCP server), ends with "(SQL statement run
outside of the ORM)".
In debug mode, the Auditor panel of the profiler lists the direct queries audited apart from the others, and says
why the others are not ([The Panel of the Profiler](../troubleshooting.md#-the-panel-of-the-profiler)).

> [!WARNING]
> These options cost a look at each statement of the connection, and `audit` one or two reads per direct statement on
> an audited table: about 0.1 ms per row of a bulk statement on MySQL and PostgreSQL, 0.5 to 0.8 ms more per
> single-row statement. Doctrine Migrations and the purgers of Doctrine Fixtures run their statements on the same
> connection: they are reported or audited too, or refused beyond `direct_queries_max_rows` (disable auditing around
> them, or use `log`). Statements run on another connection, by triggers or by foreign key cascades, and `INSERT`
> statements, are never seen. See the provider's
> [Direct queries](https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/providers/doctrine/direct-queries)
> page for how statements are recognized, every limit and the measures.

### viewer

| Type           | Default | Description                   |
|----------------|---------|-------------------------------|
| `bool\|array`  | `false` | Enable/configure audit viewer |

```yaml
# Simple enable
dh_auditor:
    providers:
        doctrine:
            viewer: true

# With options
dh_auditor:
    providers:
        doctrine:
            viewer:
                enabled: true
                page_size: 50
```

**Viewer options:**

| Option      | Type   | Default | Description         |
|-------------|--------|---------|---------------------|
| `enabled`   | `bool` | `false` | Enable the viewer   |
| `page_size` | `int`  | `50`    | Actions per page of the lists of actions; revisions per page of the revisions of an object; default entries per page of the `<twig:DhAuditor:History>` component |
| `access_log` | `bool` | `false` | Log each request of the viewer and of the export (`auditor` channel), see [Access Log](../viewer/index.md#access-log) |
| `integrity` | `bool` | `true` | Show the integrity of the chained audit tables (badges, panel, sealed actions), see [Integrity](../viewer/index.md#-integrity) |
| `cache` | `array\|bool` | on, 300 s | Cache of the action counts, the filter lists and the activity graph (`enabled`, `pool`, `ttl`), whether the graph is shown or not, see [Cache](../viewer/index.md#-cache) |
| `revert_role` | `?string` | `~` | Role of the users who may revert an action from its page; without it, the viewer writes nothing, see [Reverting an Action](../viewer/index.md#-reverting-an-action) |
| `easyadmin_dashboard` | `?string` | `~` | Class of the EasyAdmin dashboard controller that shows the viewer, see [EasyAdmin](../viewer/easyadmin.md) |
| `activity_graph` | `array` | | Activity graph of the overview (`enabled`, `days`, `layout`), see [Activity Graph](../viewer/index.md#-activity-graph) |

### retention

Scheduled pruning of audit entries with [Symfony Scheduler](https://symfony.com/doc/current/scheduler.html).
**Disabled by default**: nothing is ever deleted automatically unless `schedule` is set.

| Option            | Type      | Default | Description                                                             |
|-------------------|-----------|---------|-------------------------------------------------------------------------|
| `schedule`        | `?string` | `~`     | Cron expression (e.g. `'0 3 * * *'`, `'@daily'`) enabling scheduled pruning |
| `default_max_age` | `?string` | `~`     | ISO 8601 duration applied to entities without a `max_age` policy        |

```yaml
dh_auditor:
    providers:
        doctrine:
            entities:
                App\Entity\Payment:
                    retention:
                        max_age: 'P7Y'
                App\Entity\Session:
                    retention:
                        max_entries: 10000
            retention:
                schedule: '0 3 * * *'   # every day at 3 AM
```

A scheduled run applies the same rules as `audit:clean`, with one difference: **there is no implicit global
retention period**. Only explicit policies are applied (entity `retention` options or `#[Auditable]` values); an entity
without a policy is left untouched, unless `default_max_age` is set.

Requirements:

```bash
composer require symfony/scheduler symfony/messenger dragonmantank/cron-expression
```

Then run the schedule's worker (e.g. with a process manager):

```bash
php bin/console messenger:consume scheduler_dh_auditor_retention
```

Notes:

- Every policy is validated before anything is deleted; an invalid one makes the run fail without deleting anything.
- A scheduled run shares the `audit:clean` lock: if the command is running on the same host, the run is skipped.
- The configuration is validated when the container is built (cron expression, durations, allowed keys).

### integrity

Verifiable integrity of the audit tables: each entry is chained to the previous one of its table by a SHA-256 hash,
and checkpoints signed with an Ed25519 key seal the end of the chain. **Disabled by default.** How it works, the
database requirements and what each check detects are described in
[Verifiable integrity](https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/providers/doctrine/integrity)
(Doctrine provider) and [Compliance](https://damienharper.github.io/auditor-docs/auditor/compliance).

| Option                | Type      | Default | Description                                                              |
|-----------------------|-----------|---------|--------------------------------------------------------------------------|
| `enabled`             | `bool`    | `false` | Chain the entries of every audited entity (an entity can opt out with its own `integrity` option) |
| `signing_key`         | `?string` | `~`     | Base64 Ed25519 secret key signing the checkpoints; without it, `audit:checkpoint` refuses to seal |
| `verify_keys`         | `array`   | `[]`    | Base64 Ed25519 public keys of former signing keys, still accepted by `audit:verify` |
| `checkpoint.schedule` | `?string` | `~`     | Cron expression (e.g. `'0 * * * *'`) sealing every chained table on a schedule; needs `signing_key` |
| `timestamp.authorities` | `array` | `[]`    | RFC 3161 authorities timestamping each checkpoint: a URL, `{url, policy, name}`, or `{service}` (a `TimestampAuthorityInterface` service) |
| `timestamp.trusted_certificates` | `array` | `[]` | PEM files of the root certificates of the authorities, to verify the timestamps (relative to the project directory) |
| `timestamp.untrusted_certificates` | `array` | `[]` | PEM files of intermediate certificates the timestamps do not include (relative to the project directory) |
| `anchor.path`         | `?string` | `~`     | File each checkpoint is appended to once committed (`NdjsonCheckpointLog`; relative to the project directory; create it empty once), compared by the scheduled verifications, completed by the scheduled seals |
| `anchor.publishers`   | `array`   | `[]`    | IDs of other `CheckpointPublisherInterface` services each checkpoint is published to |
| `verify.schedule`     | `?string` | `~`     | Cron expression verifying every chained table on a schedule (`ChainVerifiedEvent` per table) |
| `verify.from_last_seal` | `bool`  | `false` | Verify only the entries written since the last seal |
| `verify.record`       | `bool`    | `true`  | Store a [verification record](https://damienharper.github.io/auditor-docs/auditor/concepts/integrity#-verification-records) of each table (signed with `signing_key`), which the viewer shows; off for a read-only database user, or a host with the verify keys but not the signing key (which cannot record: with a key, only the signed records are read) |

`integrity: true` is the same as `integrity: { enabled: true }`.

```yaml
dh_auditor:
    providers:
        doctrine:
            entities:
                App\Entity\Invoice: ~
                App\Entity\Session:
                    integrity: false    # not chained
            integrity:
                enabled: true
                signing_key: '%env(AUDITOR_SIGNING_KEY)%'
                checkpoint:
                    schedule: '0 * * * *'   # every hour
```

Generate the key pair once, keep the secret key in a secret store (an environment variable, [Symfony
secrets](https://symfony.com/doc/current/configuration/secrets.html)) and the public key wherever the logs are
verified:

```bash
php bin/console audit:integrity:keygen
```

Then create the integrity tables and columns, and check the chains at any time:

```bash
php bin/console audit:schema:update --force
php bin/console audit:verify            # exit code 1 when something was found
php bin/console audit:checkpoint        # seal by hand (and timestamp)
php bin/console audit:integrity:adopt   # chain the entries written before (optional, before the first seal)
```

Scheduled seals and verifications need the same packages as scheduled pruning, and their own worker (one for
both):

```bash
composer require symfony/scheduler symfony/messenger dragonmantank/cron-expression
php bin/console messenger:consume scheduler_dh_auditor_integrity
```

Notes:

- A run seals every chained table whose last entry is not sealed yet, and logs one `info` message per table on the
  `auditor` channel. A table that cannot be sealed is logged as an `error`, its earlier checkpoints are still
  timestamped and anchored, and the others are still sealed (so is a table whose checkpoint is stored but whose
  `CheckpointCreatedEvent` listener failed); the run then fails, so that
  Messenger reports it. Two runs never conflict: a checkpoint is written under the lock of its
  chain head.
- Give `signing_key` through an environment variable or a Symfony secret: a literal value is written in the compiled
  container (`var/cache`), where anyone who reads the cache could sign checkpoints.
- Every value can be an environment placeholder, checked at runtime: `enabled` (and the shorthand) with
  `%env(bool:…)%`, the keys, `checkpoint.schedule`, and `verify_keys`: the whole list with
  `%env(csv:AUDITOR_VERIFY_KEYS)%` (or `json:`), one key with any other placeholder. The other values (types,
  allowed keys, cron expression, a schedule without `signing_key`) are checked when the container is built.
- A scheduled verification logs one message per table on the `auditor` channel (`info`, or `error` with the first
  violations) and dispatches a `ChainVerifiedEvent` with the report: a violation does not fail the run, a table that
  cannot be read does (its event holds an `unverifiable` violation), and so does a listener of the event that fails
  (logged; the other tables are still verified).
- Keep the `doctrine_transaction` middleware off the bus that handles these messages: the seals and the verification
  records are written in transactions of their own, and a run that fails at the end would roll back the records it
  stored (on PostgreSQL, one failed write would also abort the writes after it).
- The timestamp authorities given by URL need `symfony/http-client`, `psr/http-client` and `nyholm/psr7` (checked
  when the container is built); they use the `http_client` service when there is one.
- The provider options `integrity_signing_key`, `integrity_verify_keys` and `integrity_timestamp_*` are set in this
  block only.

### Logging

No option is needed: the bundle injects the application's `logger` service into the Doctrine provider. The provider
logs, at the `error` level, the failures it cannot throw without hiding the original error, e.g. audit entries stored
on another connection that could not be deleted after their transaction was rolled back (the log context gives the
`transaction_id` and the audit table, to clean them up by hand).

With [MonologBundle](https://symfony.com/doc/current/logging.html), these messages go to the dedicated **`auditor`
channel**, as do the `info` messages of the [scheduled pruning](#retention) (one per pruned entity, or when a run is
skipped) and of the [scheduled seals](#integrity) (one per chained table), so they can be routed to their own handler:

```yaml
# config/packages/monolog.yaml
monolog:
    handlers:
        auditor:
            type: stream
            path: '%kernel.logs_dir%/auditor.log'
            level: error
            channels: ['auditor']
```

Without a `logger` service, nothing is logged.

## 📝 Complete Example

```yaml
# config/packages/dh_auditor.yaml
dh_auditor:
    enabled: true
    timezone: 'Europe/Paris'
    
    providers:
        doctrine:
            table_suffix: '_audit'
            
            ignored_columns:
                - createdAt
                - updatedAt
            
            entities:
                App\Entity\User:
                    roles:
                        view: [ROLE_ADMIN]
                
                App\Entity\Post:
                    ignored_columns:
                        - viewCount
                
                App\Entity\Comment: ~
            
            viewer:
                enabled: true
                page_size: 100
```

## 🌍 Environment-Specific Configuration

```yaml
# config/packages/dev/dh_auditor.yaml
dh_auditor:
    providers:
        doctrine:
            viewer: true

# config/packages/prod/dh_auditor.yaml
dh_auditor:
    providers:
        doctrine:
            viewer:
                enabled: true
                page_size: 50
```

## 🔐 Using Environment Variables

```yaml
dh_auditor:
    enabled: '%env(bool:AUDITOR_ENABLED)%'
    timezone: '%env(AUDITOR_TIMEZONE)%'
```

---

## 🚀 Next Steps

- 🏷️ [Entity Attributes](attributes.md) - Configure entities with PHP attributes
- 🗄️ [Storage Configuration](storage.md) - Multi-database setup
- 🔧 [Customization](../customization/index.md) - Custom providers
