---
description: Find the upgrade guide between auditor-bundle major versions, the supported versions and the audit table schema commands to run after an upgrade.
---

# Upgrade Guide

> **Navigate between major versions of auditor-bundle**

This section contains upgrade guides for major versions.

## 📚 Upgrade Guides

- ⬆️ [Upgrading to 8.0](v8.md) - From 7.x to 8.0
- ⬆️ [Upgrading to 7.0](v7.md) - From 6.x to 7.0
- ⬆️ [From 6.x on Symfony 7.4](#-from-6x-on-symfony-74) - From 6.x directly to 8.5 or later, below
- ⬆️ Upgrading to 8.5 - From 8.4 to 8.5, below
- ⬆️ Upgrading to 8.4 - From 8.3 to 8.4, below
- ⬆️ Upgrading to 8.3 - From 8.2 to 8.3, below
- ⬆️ Upgrading to 8.2 - From 8.1 to 8.2, below

## 🧭 From 6.x on Symfony 7.4

8.5 supports Symfony 7.4 (LTS), like 6.x. 7.x does not: upgrade directly from 6.x to 8.x, without moving the application
to Symfony 8 first. You need PHP 8.4, DBAL 4.6, ORM 3.7 and DoctrineBundle 3.

1. Update to the latest 6.x and run `bin/console audit:schema:update --force`.
2. Follow the [upgrade guide to 8.0](v8.md) up to the update of the packages (its step 3).
3. Apply the code changes of [7.0](v7.md) and [8.0](v8.md) together. The attributes come first:
   replace `DH\Auditor\Provider\Doctrine\Auditing\Annotation\{Auditable,Ignore,Security}` with
   `DH\Auditor\Attribute\*`.
4. Resume the guide to 8.0 at its step 4: `audit:schema:migrate` converts the audit tables of 6.x directly.

> [!CAUTION]
> Do not run `audit:schema:migrate` before step 3: an entity still marked with the former attribute is not audited any
> more, so the command skips its audit table without an error, and may report that there is nothing to migrate.

## ⬆️ Upgrading to 8.5

No schema change. Run `assets:install`: `app.css` changed.

- **Symfony 7.4 (LTS)** is supported, with auditor 5.4 and auditor-doctrine-provider 2.4 or later.
- **EasyAdmin**: with EasyAdmin 5.12 or later, `HistoryField` shows the actions in the Timeline component of EasyAdmin
  (see [Timeline](../viewer/easyadmin.md#timeline)). An override of `History/_row.html.twig` no longer applies to the
  field: override `EasyAdmin/_timeline.html.twig`, or keep the rows with
  `setCustomOption(HistoryField::OPTION_TIMELINE, false)`. The field also marks the sealed actions.
- **Templates**: `History/_row.html.twig` now includes `History/_heading.html.twig` (author and phrase) and
  `History/_details_toggle.html.twig`. An override of the row keeps working.

## ⬆️ Upgrading to 8.4

No schema change. Run `assets:install`: `app.css` changed.

- **Viewer cache**: `viewer.cache` (`enabled`, `pool`, `ttl`) sets the cache of the action counts, the filter lists and
  the activity graph (see [Cache](../viewer/index.md#-cache)). It replaces `viewer.activity_graph.cache`, still read for
  the keys that `viewer.cache` leaves out. With the activity graph disabled, the counts and the filter lists are now
  cached too, 5 minutes by default, instead of being computed on every page load: set `viewer.cache: false` to keep them
  live. Each database now has its own cached values: an application that switches databases (one per tenant) no longer
  reads the counts and the user names of one in another, as it could with the activity graph on. A pool left under
  `activity_graph.cache` with the graph disabled is now used, so it must exist.

## ⬆️ Upgrading to 8.3

8.3 needs `damienharper/auditor-doctrine-provider` 2.3. The schema only changes when
[integrity](../maintenance/integrity.md) is turned on (it is off by default): then run `audit:schema:update`. With
`mcp` on, `damienharper/auditor-mcp` must be 1.1 or later. Run `assets:install`: `app.css` changed.

- **Integrity**: `providers.doctrine.integrity` turns on the hash chain, the signed checkpoints and the scheduled seals
  and verifications (see [Integrity](../maintenance/integrity.md)); each verification is stored, unless
  `integrity.verify.record` is false (a host with the verify keys only, or a read-only database user).
- **Viewer**: with integrity on, the overview lists the chained tables, the entity stream shows a panel (block
  `dh_auditor_integrity`) and the actions covered by the last seal are marked (see
  [Integrity](../viewer/index.md#-integrity), `viewer.integrity` to hide it). A template that overrides
  `Audit/audits.html.twig` gets `integrity` (by audit table), `Audit/entity_stream.html.twig` gets `integrity` (null
  when the entity is not chained) and `History/_row.html.twig` gets `row.sealed` (the date of the seal, or null).
- **MCP**: the `get_integrity_status` tool (`mcp.integrity_status`).

## ⬆️ Upgrading to 8.2

8.2 needs `damienharper/auditor-doctrine-provider` 2.2 and no schema change.

- **Entity stream** (`/audit/{entity}`): **Show older actions** loads the next actions below the list through a cursor
  (`?after=`), instead of numbered pages (`?page=`, now ignored): a page costs the same at any depth. The header count
  and the filter lists are cached with the activity graph (see the
  [viewer](../viewer/index.md#entity-stream-auditentity)). A template that overrides `Audit/entity_stream.html.twig`
  gets `actionCount`, `more`, `moreRoute` and `moreRouteParameters`; `paginator` is still passed, with a single page.
- **Lists of actions**: the technical details of an action are loaded by `viewer.js` when they are opened (a template
  that overrides `History/_row.html.twig` gets `details_url`, and renders `History/_details.html.twig` inline when it
  is null). They are fetched from the same origin: a Content-Security-Policy must allow it (`connect-src` or
  `default-src` with `'self'`). Without JavaScript, the toggle leads to
  the page of the action.
- **`batch_size`** now defaults to `'auto'` in the Doctrine provider: audit entries are written with multi-row
  `INSERT`s unless a `LifecycleEvent` listener runs after the auditor's subscriber (see
  [batch_size](../configuration/index.md#batch_size)).

## 📋 Version Support

| Version | Status                 | Support Until |
|:--------|:-----------------------|:--------------|
| 8.x     | Active development 🚀  | Current       |
| 7.x     | Bug and security fixes | Until next major |
| 6.x     | End of Life            | -             |

## ✅ General Upgrade Process

> [!IMPORTANT]
> Always follow these steps when upgrading:

1. 📖 **Read the upgrade guide** for your target version
2. 📦 **Update dependencies** in `composer.json`
3. 🔄 **Run Composer update**
4. 🗑️ **Clear cache**
5. ⚙️ **Update configuration** if needed
6. ✅ **Run tests**

```bash
# Update dependencies
composer update damienharper/auditor damienharper/auditor-bundle

# Clear cache
bin/console cache:clear

# Run tests
bin/phpunit
```

## 🗄️ Schema Updates

After upgrading, always check if audit tables need updating.

**For fresh installations or existing v2 tables:**

```bash
# Preview changes
bin/console audit:schema:update --dump-sql

# Apply changes
bin/console audit:schema:update --force
```

**When upgrading from auditor-bundle 7.x or earlier (existing audit data):**

> [!CAUTION]
> `audit:schema:update` refuses to run if any audit table still has the legacy v1 schema. Run `audit:schema:migrate` first to preserve your data, then run `audit:schema:update`.
> The migration drops the legacy columns and cannot be undone: back up the audit tables, stop writing audits
> while it runs, and follow the [8.0 upgrade steps](v8.md#-upgrade-steps) in their order.

```bash
# Migrate legacy audit tables to v2 (converts the existing entries, then drops the legacy columns)
bin/console audit:schema:migrate --force --convert-all

# Then apply any remaining schema changes
bin/console audit:schema:update --force
```
