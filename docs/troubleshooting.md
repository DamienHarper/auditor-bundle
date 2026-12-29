---
description: "Find out why a change of an entity is not audited in a Symfony application: the audit:doctor command, the Auditor panel of the Symfony profiler, and the usual reasons."
---

# Troubleshooting

> **Why is this change not audited?**

Two tools answer that question: `audit:doctor` checks the setup, and the panel of the profiler tells what became of the
changes of one request.

## 🩺 The `audit:doctor` Command

```bash
bin/console audit:doctor                      # the whole setup
bin/console audit:doctor --env=prod           # in the environment that has the problem
bin/console audit:doctor 'App\Entity\Post'    # one entity, field by field
```

It checks the configuration, the entity managers, the Doctrine listeners and middleware, the attributes, the fields and
the audit tables, tells what to do about each problem, and writes nothing to the database. It exits with `1` when changes
cannot be audited, or when the given entity is not: it can guard a deployment. See
[every check, and what the command cannot tell](https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/commands#-auditdoctor):
it does not read the code that makes the changes, nor try to write an entry, and another process (a Messenger worker
started before the last deployment) may run with another configuration.

## 🔎 The Panel of the Profiler

In debug mode, with `symfony/web-profiler-bundle`, the profiler of each request has an **Auditor** panel. There is
nothing to configure. It lists:

- **The changes not audited**, with the reason: the entity is not audited, none of the changed fields is, the
  transaction was rolled back, a listener of `LifecycleEvent` stopped the entry…
- **The direct queries** on the tables of the audited entities: DQL `UPDATE` and `DELETE`, statements run on the
  connection (`INSERT` included), with the reason they are not audited. By default auditor only sees the changes made
  by a flush; with
  [`direct_queries: audit`](configuration/index.md#direct_queries-direct_queries_max_rows-direct_queries_unsupported)
  their `UPDATE`, `DELETE` and `INSERT` statements are audited, and listed apart (**Direct queries audited**, with the
  number of rows changed), and their entries are marked as a direct query among the audited changes. A statement that
  the provider refused (`direct_queries_unsupported: throw`) did not run, and is not listed.
- **The audited changes**, with the fields left out of the entry and the reason.

The toolbar shows the number of audit entries. It turns yellow when something is probably missing by mistake: an audited
entity on an entity manager that is not in `auditing_services`, a direct query not audited, or an entry that nothing
explains. An
entity that the configuration leaves out is listed, without a warning.

A console command has a profile too when it runs with `--profile`.

> [!NOTE]
> - The values are not shown, only the names of the changed fields. The direct queries are shown as they are written,
>   without their parameters.
> - A direct query is recognized by its first words (`INSERT INTO`, `UPDATE`, `DELETE FROM`): a `TRUNCATE`, or a
>   statement that begins with a `WITH` clause, is listed only when `direct_queries` (`warn` or `audit`) tells of it. A
>   statement run by a listener during a flush is taken for a part of it (the provider audits it with
>   `direct_queries: audit`, the panel does not list it).
> - What the provider did with a direct query is read from its `DirectQueryEvent`, matched by connection and SQL: a
>   middleware that rewrites the SQL between the panel and the provider leaves them unmatched, and the query is listed
>   as not audited. "Audited" means that its changes are recorded: their entries are written at the commit.
> - The panel keeps the first 1,000 changes and the first 1,000 direct queries of a request, and says when there were
>   more. The runs of one query are counted on one line.
> - Nothing is recorded, nor registered, without debug mode.

## 💡 Usual Reasons

| What happens | What to do |
|---|---|
| Nothing is audited, and `audit:doctor` says that the Doctrine provider is not registered | Configure `dh_auditor.providers.doctrine` for this environment (is the file under `config/packages/dev/`, or in a `when@dev` block?) |
| The entity has no `#[Auditable]` attribute | Add it, or list the entity under [`entities`](configuration/index.md#entities) |
| `#[Auditable]` was just added, and is not seen in production | Clear the metadata cache of Doctrine: the attributes are cached with it |
| Another entity manager writes the entity | Add it to [`auditing_services`](configuration/index.md#auditing_services) |
| The upgrade to a new major version left attributes of the former namespace in the entities: PHP ignores them silently | Use `DH\Auditor\Attribute\*` (see the [upgrade guides](upgrade/index.md)) |
| The change is made by a DQL `UPDATE` / `DELETE` or by SQL | Load the entities and flush them |
| The flush fails because an audit table does not exist | Run `audit:schema:update --force`, or generate a migration |

## ⚠️ Limitations

auditor only hears the changes made by a flush of an auditing entity manager. Whatever the configuration, it never audits:

- DQL `UPDATE` / `DELETE` and raw SQL,
- what the database does by itself: `ON DELETE CASCADE`, `ON DELETE SET NULL`, triggers,
- what an `onFlush` listener with a priority lower than `-1024` adds to the flush.

See the [limitations of the Doctrine provider](https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/providers/doctrine/#-limitations)
for the other ones: composite primary keys, subclasses, and what becomes of the entries when a flush fails.
