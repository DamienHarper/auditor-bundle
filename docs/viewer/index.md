---
description: "Enable, secure and customize the audit log viewer of auditor-bundle: routes, pages, export, activity graph, access control, URL generation and templates."
---

# Audit Viewer

> **Web interface for browsing audit logs**

The bundle includes a web interface for browsing audit logs.

## ✨ Enabling the Viewer

```yaml
# config/packages/dh_auditor.yaml
dh_auditor:
    providers:
        doctrine:
            viewer: true
```

Or with options:

```yaml
dh_auditor:
    providers:
        doctrine:
            viewer:
                enabled: true
                page_size: 50
```

## 🛤️ Routes

The viewer registers these routes:

| Route                                | URL                                | Description                         |
|--------------------------------------|------------------------------------|-------------------------------------|
| `dh_auditor_export`                  | `/audit/export`                    | Export of audit entries (streamed)  |
| `dh_auditor_list_audits`             | `/audit`                           | List all audited entities           |
| `dh_auditor_show_entity_stream`      | `/audit/{entity}/{id?}`            | Entity audit stream                 |
| `dh_auditor_show_transaction_stream` | `/audit/transaction/{hash}`        | Transaction details                 |
| `dh_auditor_revert_transaction`      | `/audit/transaction/{hash}/revert` | Revert of an action, when [`revert_role`](#-reverting-an-action) is set |
| `dh_auditor_show_user_stream`        | `/audit/user/{id}`                 | Activity timeline of one user       |
| `dh_auditor_select_revisions`        | `/audit/{entity}/{id}/revisions`   | Pick two revisions of an object     |
| `dh_auditor_compare_revisions`       | `/audit/{entity}/{id}/compare`     | Compare two revisions of an object  |

### Route Configuration

With Symfony Flex, routes are auto-configured. Otherwise, create `config/routes/dh_auditor.yaml`:

```yaml
dh_auditor:
    resource: "@DHAuditorBundle/Controller/"
    type: auditor
```

The viewer routes come from this import only, so its prefix applies to all of them. With `prefix: /admin`, the
viewer answers at `/admin/audit`:

```yaml
dh_auditor:
    resource: "@DHAuditorBundle/Controller/"
    type: auditor
    prefix: /admin
```

> [!IMPORTANT]
> The `routing.controllers` resource of the symfony/routing recipe (`config/routes.yaml`) does not load the viewer routes: an
> application that imports only `routing.controllers` has no viewer. Import the bundle routes as above.

## 📄 Pages

The viewer tells each action (a database transaction) as a phrase, such as *alice changed Status: Draft → Published
and added to Tags: symfony and audit*, with its technical details one click away. The phrases come from the
[history phrases](../customization/histories.md#-phrases): translate or describe them to speak the words of your
application. The objects they name link to their history, and are marked *(deleted)* when they no longer exist (when
their identifier is an integer or a string; an object hidden by a Doctrine SQL filter, such as a soft delete, is
marked as well).

### Overview (`/audit`)

- **Recent activity**: the last 10 actions across the audited entities the reader may view, with what they were done
  on (*alice on Post “Why audit?”: …*). An action touching many objects is summed up by type (*deleted 38 Post*); it
  is read whole, whatever the number of its entries (a page reads 1,000 entries at most: past that, the largest
  actions tell only their most recent entries).
- **What is audited**: the audited entities (their name from the `dh_auditor_fields` domain, key FQCN), their number of
  actions (as their stream counts them, [cached](#-cache) when the cache is on and no `read_scope` is
  set), their latest activity and, when enabled, their [activity graph](#-activity-graph). The list can be sorted by
  name, number of actions or latest activity (`?sort=name_asc`, `name_desc`, `count_desc`, `count_asc`,
  `activity_desc`, `activity_asc`).
- **Integrity**, when audit tables are [chained](../maintenance/integrity.md): see [Integrity](#-integrity).

### Object History (`/audit/{entity}/{id}`)

The history of one object and of the entities attached to it (`#[AuditRoot]`, `roots` entity option, see
[Histories](../customization/histories.md)), newest first, grouped by day:

- one row per action: icon, author (linked to their actions), phrase, time, origin (Web, Command line, Messenger,
  AI agent, System), blame context, an `SQL` badge for an action made by an `UPDATE`, `DELETE` or `INSERT` run outside of the ORM
  ([`direct_queries: audit`](../configuration/index.md#direct_queries-direct_queries_max_rows-direct_queries_unsupported))
  and, when the author was impersonated (switch user), who impersonated them; the whole row
  leads to the action page, the objects it names to their own history; its details list every change with its raw field and values (long texts compared word by word; a text shows between
  quotes only when it would be misread without them: empty, with spaces at its ends, or looking like a number, a
  boolean or null), the transaction and the blame, and link to the action page;
- **filters**: who, what (`insert`, `update`, `remove`, `associate`, `dissociate`), field (needs native JSON
  search), origin (`http`, `console`, `messenger`, `agent`, `system`), when (last 7, 30 or 90 days), and, when entities can
  be attached, with or without them;
- **Show older actions** reads the next `page_size` actions through a cursor (`?after=`): a link, which `viewer.js`
  loads in place; the header counts the actions of the history;
- **Who changed what last**: the 8 fields changed most recently, with who changed them and when (or *at creation*);
- **Technical side**: class, identifier, audit tables read, number of entries.

```
/audit/App-Entity-Post/42?who=12&what=update&field=status
/audit/App-Entity-Post/42?origin=console&when=30&attached=0
```

Only the `view` role of the object's class is checked: its history shows the entries of the attached entities even
to a reader who cannot view their class (their links to their own history are hidden).

### Entity Stream (`/audit/{entity}`)

Every action on an entity, with the filters of the stream: type, user (`__anonymous__` for the entries without
user), changed field, and period.

> [!NOTE]
> The changed field filter requires native JSON support (MySQL 5.7+, MariaDB 10.2.3+, PostgreSQL 9.4+, SQLite 3.38+) and an audit table migrated to the schema v2 structure (`audit:schema:migrate`). It is hidden otherwise. On large audit tables, combine it with a period: the database has to read the diffs of every entry left by the other filters.

```
/audit/App-Entity-User?type=update&user=42
/audit/App-Entity-User?type=insert&user=__anonymous__
/audit/App-Entity-User?field=email
/audit/App-Entity-User?date_from=2026-01-01&date_to=2026-03-31
```

The dates are days, inclusive, in the `dh_auditor.timezone` time zone. Filters are kept by the "Show older actions"
link.

The stream shows `page_size` actions (transactions), whatever their number of entries, each one whole; **Show older
actions** loads the next `page_size` below, through a cursor (`?after=`), as in the history of an object. A page reads
1,000 entries at most: past that, the small actions stay whole and the largest ones share the rest, each telling only
its most recent entries. Since a page starts at the cursor instead of an offset, it costs about the same at any depth
(see [Large audit tables](#-large-audit-tables)).

The header counts the actions the filters keep, and the filter lists (types, users, changed fields) are read from the
audit table. Both are kept in the [cache](#-cache) of the viewer, the count of the whole stream shared with the audit
index page: they may lag behind by up to the cache lifetime. A filtered count is cached only when its type, user and
changed field are among the filter lists and no period is set, so that free values in the URL do not fill the cache.
With the cache disabled, or with a `read_scope`, they are read on every page load (not when older actions load).

> [!NOTE]
> Up to 8.1, the entity stream had numbered pages (`?page=`). Links with `page` now open the most recent actions.

### Action (`/audit/transaction/{hash}`)

One action: its phrase, the list of what it did, then every entry it wrote (up to 200), with its table and id, raw
fields and values, the transaction (and the date of its ULID), the blame and the raw diffs, which can be copied as
JSON. Opened from the history of an object (`?root=App\Entity\Post:42`), it links to the previous and next
actions of that history. The users allowed to [revert actions](#-reverting-an-action) have a button for it.

### Actions of a User (`/audit/user/{id}`)

Everything a user did, across the audited entities the reader may view, newest first, each action with what it was
done on (*On Post “Why audit?”: …*), with filters on the entity (`on`), the type (`what`) and the period (`when`). The user is identified by the
`blame_id` recorded with each entry (up to 255 characters).

- Anonymous entries (no `blame_id`) have no page. Neither do entries recorded with an empty `blame_id`, which is what
  happens when the Symfony user class has no `getId()` method.
- Pages hold `page_size` actions, as in the entity stream: an action that wrote in several audit tables is one
  action, shown and counted once (the audit tables of one connection are read in one statement).

### Compare Revisions (`/audit/{entity}/{id}/compare`)

From the history of an object, **Compare two states** lists its revisions: pick two of them to see the state of the
object before and after the changes made between them, field by field. The page links to the previous and next
revisions, so that the comparison can be moved along the history.

## ⏪ Reverting an Action

The page of an action can revert it: the objects it created are deleted, the ones it deleted are created again, the
fields and the many-to-many links it changed are put back, all of it or nothing. This is off by default, because the
viewer is otherwise read-only. Name the role that may do it:

```yaml
dh_auditor:
    providers:
        doctrine:
            viewer:
                enabled: true
                revert_role: ROLE_AUDIT_REVERT
```

The **Revert…** button shows what would be written, and what prevents the revert (a field changed since, for instance);
nothing is written until it is confirmed. When something was changed since the action, the user chooses to revert
nothing, to leave that change as it is, or to overwrite it. If the data changes between the page and its confirmation, nothing is
written and the new plan is shown.

- The role is checked in addition to the access to the viewer, and the user must see **every** entry of the action: with
  a part of it hidden by the `view` roles or by the [`read_scope`](../configuration/index.md#root_resolver-entity_label_resolver-read_scope), there is no button, and
  the page answers `403`.
- The user needs no right on the objects themselves in your application: the role gives them all the reverts of the
  actions they see.
- The revert is audited like any other change, under the user who confirmed it, in a `revert` [blame
  context](../customization/blame-context.md) that names the action. It can be reverted as well.
- The form is protected by a CSRF token: `framework.csrf_protection` must be enabled.

### Limits of the page

- **One action at a time.** Everything a run of an AI agent changed can only be reverted with the command.
- **All of the action, or nothing**: the user cannot choose the objects or the fields to put back.
- **The role** gives all the reverts of the actions the user sees: there is no right per entity, and no second person to
  approve.
- **Some reasons are in English**, whatever the language of the viewer: the ones given by the database or by a listener.
- **An object that the user may not see is not named** in what prevents the revert, nor with a `read_scope` when it lets
  them read none of its entries: they are only told that there is one.
- **With a `read_scope` that hides a part of the history of an object**, its values are shown as `***`, and the reason
  given by the database is left out: they may come from the entries that the user may not see. The revert writes them all
  the same.
- **What happened outside of the database is not undone**, and the page does not tell it (an e-mail, a payment).

What can be reverted, and the limits, are described in the documentation of the
[Doctrine provider](https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/providers/doctrine/revert).
The [`audit:revert`](https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/commands#-auditrevert)
command does the same from a terminal, for one or several actions, or for everything a run of an [AI
agent](../customization/blame-context.md#-ai-agents) changed. It checks no role.

## 📤 Export

`/audit/export` streams audit entries, so that large exports do not load everything in memory:

| Parameter   | Description                                                                  |
|-------------|------------------------------------------------------------------------------|
| `format`    | `ndjson` (default, recommended for large exports), `json` or `csv`           |
| `entity`    | Entity to export (`App-Entity-User`); all the entities the user can view when omitted |
| `id`        | Object ID                                                                    |
| `from`, `to`| Creation date range (ISO 8601, e.g. `2026-01-01`), see below                 |
| `blame_id`  | User ID                                                                      |
| `anonymize` | `1` to remove the user (ID, name, class, firewall, impersonator) and the IP address |

```
/audit/export?entity=App-Entity-User&format=csv&from=2026-01-01
```

Each entry carries the blame as flat fields: `blame_id`, `blame_user`, `blame_user_fqdn`, `blame_user_firewall`,
`blame_impersonator_id`, `blame_impersonator` and `blame_impersonator_fqdn` (the user who impersonated the author, if
any), `ip` and `blame_via`.

`from` and `to` are read in the timezone of the auditor (`timezone` option), in which the entries are stored; a date
with an offset is converted to it (`2026-01-01T00:00:00+02:00`, written `2026-01-01T00:00:00%2B02:00` in a URL, where
`+` stands for a space). A `to` date without a time (`2026-12-31`) includes the whole day; a `from` date later than the
`to` date is refused (400).

The CSV follows RFC 4180: a quote inside a cell is doubled and the backslash is no escape character (read it with
`fgetcsv($handle, escape: '')`). Cells are written as they are: a value that starts with `=`, `+`, `-` or `@` may be
taken for a formula by a spreadsheet, so import the file as text.

The export follows the same access rules as the viewer (see [Access Control](#-access-control)): an entity the user
cannot view is refused, or left out when no entity is given. From the command line, the provider's `audit:export`
command offers the same filters.

## 📊 Activity Graph

Each entity card displays a visual sparkline graph showing audit activity over time: one bar per day, the number of
actions (database transactions) of that day, as the stream of the entity counts them on that day. A bar leads to that
stream.

### Configuration

```yaml
dh_auditor:
    providers:
        doctrine:
            viewer:
                enabled: true
                activity_graph:
                    enabled: true       # Show/hide the graph (default: true)
                    days: 30            # Number of days to display (default: 30, max: 30)
                    layout: 'bottom'    # Graph layout: 'bottom' or 'inline' (default: 'bottom')
```

The graph is kept in the [cache](#-cache) of the viewer.

### Layout Options

| Layout   | Description                                                       |
|----------|-------------------------------------------------------------------|
| `bottom` | Sparkline displayed below the entity info, full width (default)  |
| `inline` | Compact sparkline displayed in the header row, next to the number of actions |

### Display Behavior

| State                            | Behavior                                         |
|----------------------------------|--------------------------------------------------|
| Graph disabled (`enabled: false`)| Activity graph section is completely hidden      |
| Graph enabled, no data           | Placeholder with "No recent activity" message    |
| Graph enabled, with data         | Bars are normalized (tallest bar = 100%)         |

## 🗄️ Cache

Counting the actions of a large audit table is slow. The viewer keeps in a cache pool:

- the number of actions of each entity, shown on the audit index page and in the header of its stream;
- the filter lists and the filtered counts of the entity stream;
- the authors of the history of an object;
- the [activity graph](#-activity-graph).

These values may lag behind by up to the lifetime of the cache. The actions themselves are always read from the audit
tables.

```yaml
dh_auditor:
    providers:
        doctrine:
            viewer:
                enabled: true
                cache:                  # or `cache: false` to compute them on every page load
                    enabled: true       # Enable caching (default: true)
                    pool: 'cache.app'   # Cache pool service ID (default: 'cache.app')
                    ttl: 300            # Lifetime in seconds (default: 300)
```

The cache does not depend on the activity graph: the counts are cached with the graph disabled too.

With a `read_scope`, the graph and the counts only cover the actions the scope lets the reader see, and are never
cached: the scope depends on the reader (a tenant, for instance), so they are computed on every page load.

Each database has its own cached values, so an application that switches databases (one per tenant) can share the pool
between them. The key holds the server, the file and the name of the connection parameters, and the current database
(with the schemas of the `search_path` on PostgreSQL), which takes one short query per cached value. Only the database is
told apart, not what a user may see in it: with row-level security, set a
[`read_scope`](../configuration/index.md#root_resolver-entity_label_resolver-read_scope) or turn the cache off. Do it too
when a DBAL middleware changes the server only, for databases that have the same name.

> [!NOTE]
> Up to 8.3, these options were under `activity_graph.cache`, and nothing was cached with the graph disabled. They are
> still read there, for each key that `viewer.cache` leaves out.

### Cache with Tags

If your cache pool supports tags (`TagAwareCacheInterface`), the bundle uses the tag `dh_auditor.activity` for efficient cache invalidation.

### 🗑️ Clear Cache Command

Clear the cache of the viewer manually:

```bash
# Clear the whole cache
php bin/console audit:cache:clear

# Clear cache for a specific entity
php bin/console audit:cache:clear --entity="App\Entity\User"
```

For one entity, the command clears its graph, its number of actions, the filter lists of its entity stream and its
filtered counts, and the authors of the histories it is part of, on any cache pool and for every database that shares it
(run it for each tenant when each has its own pool or namespace). The former values are no longer read, but stay in the
pool until they expire (`cache:pool:prune` removes them from a pool that does not do it itself, such as a filesystem one).

> [!IMPORTANT]
> Clearing all cache requires a cache pool that supports tags. If your cache pool doesn't support tags, you can only clear cache for specific entities.

## 🔐 Integrity

When audit tables are [chained](../maintenance/integrity.md), the viewer shows what their last recorded verification
found (see [Verification records](https://damienharper.github.io/auditor-docs/auditor/concepts/integrity#-verification-records)):

- the **overview** lists the chained tables the reader may view, with a badge: *Verified* (intact at the last
  verification), *Violations*, *Not verified* (no record yet: run `audit:verify`), *Untrusted record* (the signature
  of the last record does not verify), plus *Late* when two runs of `integrity.verify.schedule` went by without
  recording (the run in progress not counted; never when `verify.record` is false); then when it ran, its findings by
  kind, the last seal (timestamped or not) and the entries written since;
- the **entity stream** of a chained entity shows the same as a panel above its actions (block
  `dh_auditor_integrity`);
- each action whose changes shown are all covered by the last seal of their tables (between the start of the chain,
  as the last verification found it, and the entry of the seal) shows a *Sealed* mark: a change of them would break
  that signed seal. The mark covers the changes the page shows (on the stream of an entity, those of its table): an
  action that also changed an entity whose table is not chained shows none where those changes are shown. The marks need a verification of the whole
  table recorded once, and again after a failure (a verification from the last seal does not see the start of the
  chain, nor the entries the seal covers: *Violations* stays until a verification of the whole table passes).

Nothing is verified when a page loads: a page reads four rows per chained table (the last record, the last seal, the
entries written since it, up to 10,001, and the adoption in progress), and the records back to the last verification
of the whole table when the last ones are verifications from the last seal. The entities follow the `view` roles. A
record is trusted only signed when the signing key is configured, and its signature is checked with the verify keys:
give the viewer host the public keys at least (`signing_key` or `verify_keys`), otherwise a record is shown as found,
unchecked. No hash, key nor signature is shown.

A status is the one of the whole audit table: the `read_scope` does not narrow it, so its counts (entries verified,
written since the last seal, violations) include the rows that the scope hides. Where they would tell a user about the
activity of others (a table shared by tenants), turn it off with `viewer.integrity: false`:

```yaml
dh_auditor:
    providers:
        doctrine:
            viewer:
                enabled: true
                integrity: false
```

## ⚡ Large audit tables

What the viewer costs on an audit table of 1,000,000 entries (MySQL 8.4, `page_size` 50, 5 entries per action,
median of 5 requests; 8.1 against 8.2):

| Page | 8.1 | 8.2 |
|------|-----|-----|
| Entity stream, first page | 934 ms | 34 ms (896 ms when the cache is cold) |
| Entity stream, 50th page | 958 ms | 36 ms (38 ms loaded in place) |
| Entity stream filtered by type | 3,545 ms | 29 ms (3,390 ms when the cache is cold) |
| Object history | 11.5 ms | 8.0 ms |
| Actions of a user | 42.7 ms | 30.0 ms |
| HTML of the entity stream | 1,091 KB | 316 KB |

- **Counting is what costs**: the number of actions in the header of the entity stream is a pass over the matching
  entries. It is [cached](#-cache), so that only the first visit in a cache lifetime pays it; "Show older actions"
  never counts. The overview counts the actions of every entity, cached the same way. A filter on a large table makes
  that first count longer (here, 3.4 s for a type that keeps two thirds of the entries): a period (`date_from`,
  `date_to`) keeps it short.
- **Any depth costs the same**: the stream is read by cursor, from the last action shown, never by offset.
- **Details on demand**: the lists render the toggle of the technical details of each action, and `viewer.js` loads
  them from the server when they are opened, four at a time when "Expand all" opens them all (without JavaScript, the
  toggle leads to the page of the action). The phrase of an action is rendered once for every screen width.
- **Word by word comparison**: a long text change is compared at a cost that grows with the number of changed words,
  not with the length of the text: 0.3 ms for 200 words with one in ten changed (7.2 ms and 4.8 MB in 8.1), 9.6 ms for
  2,000 words, the limit. A text with more than 500 changed words, spaces and punctuation marks included, is shown as
  its old and new values.

On tables of several million entries, the first load of the overview after the cache expires may take seconds or
minutes: raise `viewer.cache.ttl` to make it rarer, and turn the activity graph off (or lower its `days`) if its queries
are the slow ones:

```yaml
dh_auditor:
    providers:
        doctrine:
            viewer:
                enabled: true
                cache:
                    ttl: 3600
                activity_graph:
                    enabled: false
```

## 🎨 Theme

The viewer follows the conventions of [shadcn/ui](https://ui.shadcn.com) without depending on it: every color of its
templates is a CSS variable, exposed to Tailwind as a `dh-*` color (`dh:bg-dh-card`, `dh:text-dh-muted-foreground`,
`dh:border-dh-input`…). The palette is neutral and the primary button near black; the teal of the auditor logo marks the activity
bars, the selected revision and the focus ring (`dh-brand`), and, darkened to read as text, the links, the time of an
action and the current page (`dh-link`). The icon of an action tells its meaning: green for a creation, red for a
deletion, blue for any other change. Controls share one size (`dh:h-8`, `dh:rounded-lg`), badges are pills (`dh:h-5`).

Every Tailwind class of the templates carries the `dh:` prefix (`dh:hidden`, `dh:sm:inline`, `dh:hover:bg-dh-accent`…),
and the theme variables of Tailwind in `bundles/dhauditor/app.css` are `--dh-*` ones (`--dh-spacing`, `--dh-text-sm`…):
none of them meets a class or a variable of an application that uses Tailwind too, whatever the order of the
stylesheets on the page.

The tokens live in `src/Resources/assets/css/theme.css`, already compiled into `bundles/dhauditor/app.css`:

| Token                                         | Role                                             |
|-----------------------------------------------|--------------------------------------------------|
| `--dh-background`, `--dh-foreground`          | Page                                             |
| `--dh-card`, `--dh-card-foreground`           | Cards, tables                                    |
| `--dh-primary`, `--dh-primary-foreground`     | Primary button (Apply), checkboxes               |
| `--dh-muted`, `--dh-muted-foreground`         | Table headers, icons, secondary text             |
| `--dh-accent`, `--dh-accent-foreground`       | Hovered and selected rows                        |
| `--dh-border`, `--dh-input`, `--dh-ring`      | Borders, control borders, focus ring             |
| `--dh-brand`, `--dh-brand-from`, `--dh-brand-to` | Teal of the logo (bars, selection), its gradient |
| `--dh-deleted`, `--dh-inserted` (+ `-foreground`) | Removed and added text in the diffs          |
| `--dh-warning` (+ `-foreground`, `-border`)   | Notices of the comparison page                   |
| `--dh-link`, `--dh-link-foreground`           | Links, the clickable time of an action, current page |
| `--dh-create`, `--dh-update`, `--dh-delete` (+ `-foreground`) | Icon of an action by its meaning     |

Redefine any of them to restyle the viewer, after the bundle stylesheet (for instance in a stylesheet block of an
overridden `layout.html.twig`):

```css
:root { --dh-primary: #4f46e5; --dh-brand: #4f46e5; }
.dark { --dh-primary: #a5b4fc; --dh-brand: #a5b4fc; }
```

## 🌙 Dark Mode

The viewer includes a dark/light mode toggle button in the header. The dark values of the tokens apply under a `dark`
class on an ancestor, set on `<html>` by `viewer.js`, or under the one of EasyAdmin (`ea-dark-scheme`). A layout with a
color scheme of its own loads the script with `data-dh-auditor-theme="host"`: it then leaves the scheme alone.

### Behavior

- **Default**: Follows system preference (`prefers-color-scheme`)
- **Manual toggle**: Click the sun/moon icon in the header
- **Persistence**: User preference is saved in `localStorage`

The toggle works without page reload and persists across sessions.

## 🔐 Content Security Policy

The viewer carries no inline script, event handler attribute nor `style` attribute: its behaviours (theme, sort of
the entity list, filters submitted on change, technical mode, copy of the raw diffs, older actions loaded in place)
live in `bundles/dhauditor/viewer.js`, loaded by `standalone_layout.html.twig` (`EasyAdmin/layout.html.twig` in an
[EasyAdmin](easyadmin.md) dashboard), and its styles in `bundles/dhauditor/app.css` and `bundles/dhauditor/preflight.css`. It therefore works under a strict policy such as
`script-src 'self'; style-src 'self'`, as long as the bundle assets are served from your origin
(`bin/console assets:install`).

## 🔒 Access Control

### Via Configuration

```yaml
dh_auditor:
    providers:
        doctrine:
            entities:
                App\Entity\User:
                    roles:
                        view:
                            - ROLE_ADMIN
```

### Via Attributes

```php
#[Audit\Auditable]
#[Audit\Security(view: ['ROLE_ADMIN'])]
class User {}
```

### Via Symfony Security

```yaml
# config/packages/security.yaml
security:
    access_control:
        - { path: ^/audit, roles: ROLE_ADMIN }
```

The rule must match the path the viewer is imported at: with `prefix: /admin`, write `^/admin/audit`.

> [!WARNING]
> When neither the entity nor its scope requires roles, the default role checker grants the viewer to every visitor.
> Protect the imported path with an `access_control` rule (or a firewall) unless the audits are meant to be public.

> [!NOTE]
> In association diffs (`associate` / `dissociate`), the related entity links to its audit stream
> only when the current user can open it: the entity must be audited and its `view` roles granted.
> Otherwise it is displayed as plain text. Templates can apply the same rule with the
> `dh_auditor_is_viewable(entity)` Twig function (an entity object or class name).

### Access Log

The access log tells who read or exported the audit: one line per request of the viewer (its reverts included) and of the export, at the
`info` level, in the `auditor` channel with MonologBundle. It is off by default:

```yaml
dh_auditor:
    providers:
        doctrine:
            viewer:
                enabled: true
                access_log: true
```

`access_log` must be a boolean (an environment variable is refused).

```
Audit viewer request: dh_auditor_export {"route":"dh_auditor_export","method":"GET","route_params":[],"query":{"format":"csv","entity":"App-Entity-User","from":"***"},"unknown_params":0,"status":200,"user":"admin@example.com","impersonator":null,"ip":"192.168.1.42"}
```

The context holds:

- `route` and `route_params`: the page (the entity, the object id, the transaction or the user it shows), also when
  EasyAdmin runs it for another URL (`/admin?routeName=dh_auditor_export`);
- `method`: `POST` for a revert, `GET` for its plan and for the other pages;
- `query`: the parameters of the query string that the viewer and the export read, with the values of the filters
  replaced with `***`, and the `conflict` strategy that the form of a revert sends. Only values from a closed set are kept: `format`, `anonymize`, `attached`, `what`, `type`,
  `origin`, `when`, `sort`, `conflict` and `page` when the value is one they accept, `entity` when it names an audited entity. A
  searched value, or a value that `#[Mask]` keeps out of the audit, never reaches the log;
- `unknown_params`: the number of the other parameters, whose names are not logged either;
- `status`: the status code of the response. A request denied by an `access_control` rule or by the `view` roles is
  logged (`401`, `403`, or the redirection to the login page). For an export, the status is known when the download
  starts: a `200` does not tell that the stream ended without error. Nothing is logged while auditor is disabled;
- `user`: the user identifier, null for an anonymous request; `impersonator`: the identifier of the user who
  impersonates it (`switch_user`), null otherwise;
- `ip`: the client IP given by the `security_provider`, as in the audit entries: anonymized when
  [`anonymize_ip`](../configuration/index.md#anonymize_ip) is on.

To keep these lines apart, route the channel to a handler of its own:

```yaml
# config/packages/monolog.yaml
monolog:
    channels: [auditor]
    handlers:
        audit_access:
            type: stream
            path: '%kernel.logs_dir%/audit_access.log'
            level: info
            channels: [auditor]
```

> [!NOTE]
> The access log is an application log, written by Monolog: nothing goes to the audit tables, and reads of the audited
> entities themselves (outside the viewer, or through the `<twig:DhAuditor:History>` component) are not logged.

## 🔗 URL Format

Entity namespaces use dashes instead of backslashes:

```
App\Entity\User → App-Entity-User
```

Helper methods:

```php
use DH\AuditorBundle\Helper\UrlHelper;

// Namespace to URL parameter
$param = UrlHelper::namespaceToParam('App\Entity\User');
// Returns: 'App-Entity-User'

// URL parameter to namespace
$namespace = UrlHelper::paramToNamespace('App-Entity-User');
// Returns: 'App\Entity\User'
```

## 🔧 Generating URLs

Link your own pages to the viewer with the `AuditViewerUrlGenerator` service (autowirable) or its
Twig functions. They hide the route names and parameters of the viewer, and the encoding of the
entity class in its URLs.

### Twig

```twig
{# Audit stream of an entity: an object, or a class name with an optional id #}
<a href="{{ dh_auditor_entity_url(post) }}">History</a>
<a href="{{ dh_auditor_entity_url('App\\Entity\\Post') }}">All posts</a>
<a href="{{ dh_auditor_entity_url('App\\Entity\\Post', 42, {what: 'update'}) }}">Updates of post #42</a>

{# Transaction and user timeline #}
<a href="{{ dh_auditor_transaction_url(entry.transactionId) }}">Transaction</a>
{# ... opened from the history of post #42: the action page offers its previous and next actions #}
<a href="{{ dh_auditor_transaction_url(entry.transactionId, root: 'App\\Entity\\Post:42') }}">Transaction</a>
<a href="{{ dh_auditor_user_url(entry.userId) }}">User activity</a>

{# Absolute URL, e.g. in an email #}
{{ dh_auditor_entity_url(post, absolute: true) }}
```

Each function returns `null` when the viewer cannot show the page: viewer disabled, auditor
disabled, entity not audited, entity not persisted yet, or an entry without user (anonymous change) or without
transaction id. Access rights are not checked: combine
the link with `dh_auditor_is_viewable()` to show it only to users allowed to open it.

```twig
{% set history_url = dh_auditor_entity_url(post) %}
{% if history_url and dh_auditor_is_viewable(post) %}
    <a href="{{ history_url }}">History</a>
{% endif %}
```

### PHP

```php
use DH\AuditorBundle\Viewer\AuditViewerUrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

public function __construct(private AuditViewerUrlGenerator $auditUrls) {}

// Audit stream of an entity object (its identifier is read from the entity)
$url = $this->auditUrls->generateEntityUrl($post);

// Audit stream of a class, of one object, with viewer filters
$url = $this->auditUrls->generateEntityUrl(Post::class);
$url = $this->auditUrls->generateEntityUrl(Post::class, 42, ['what' => 'update', 'who' => '42']);

// Absolute URL
$url = $this->auditUrls->generateEntityUrl($post, referenceType: UrlGeneratorInterface::ABSOLUTE_URL);

// Transaction and user timeline
$url = $this->auditUrls->generateTransactionUrl($entry->transactionId);
$url = $this->auditUrls->generateUserUrl($entry->userId);
```

The filters are the query parameters of the page: `type`, `user`, `field`, `date_from`, `date_to` and `page` for
the stream of an entity; `what`, `who`, `field`, `origin`, `when` and `attached` for the history of an object, which
gets the `type` and `user` filters as `what` and `who`. The identifier of an entity object is converted like the `object_id` stored in
the audit table (UUID, enum, custom type), and a Doctrine reference is not loaded to read it.

## 🎨 Customization

### Override Templates

Create files in `templates/bundles/DHAuditorBundle/`:

```
templates/bundles/DHAuditorBundle/
├── Audit/
│   ├── audits.html.twig              # Overview
│   ├── object_history.html.twig      # History of an object
│   ├── entity_stream.html.twig       # Stream of an entity
│   ├── transaction_stream.html.twig  # Action
│   ├── user_stream.html.twig         # Actions of a user
│   ├── revisions.html.twig           # Revisions of an object
│   ├── compare.html.twig             # Comparison of two revisions
│   └── helpers/
│       ├── helper.html.twig          # Helper macros
│       └── pager.html.twig           # Pagination
├── History/
│   ├── _actions.html.twig            # Actions grouped by day, and the link to older ones
│   ├── _row.html.twig                # One action
│   ├── _heading.html.twig            # Author and phrase of an action
│   ├── _details_toggle.html.twig     # Technical details of an action, closed until opened
│   ├── _details.html.twig            # Technical details of an action
│   ├── _macros.html.twig             # Icons, origin badges, day headings, change rendering
│   ├── phrase.html.twig              # A phrase
│   └── object_reference.html.twig    # An object named by a phrase
├── Component/
│   └── History.html.twig             # <twig:DhAuditor:History> component
├── EasyAdmin/
│   ├── layout.html.twig              # The viewer in an EasyAdmin dashboard
│   ├── history_field.html.twig       # HistoryField
│   └── _timeline.html.twig           # Its actions in the Timeline component of EasyAdmin (5.12 or later)
├── standalone_layout.html.twig       # Layout of the bundle
└── layout.html.twig                  # Layout of the pages: one of the two above, or yours
```

> [!NOTE]
> The changeset of a JSON column is a deep diff: a tree whose leaves are `{new}`, `{old}` or `{new, old}`.
> A JSON object whose own keys are `new`/`old` therefore looks like a field diff, so a custom template must not
> tell them apart by their keys. Use `entry.isDeepDiff(field)` for the root of a changeset, and the
> `dh_auditor_is_diff_leaf(node)` Twig function for the nodes inside a deep diff.

> [!IMPORTANT]
> `bundles/dhauditor/app.css` only contains the classes of the bundle templates, with the `dh:` prefix. An overridden
> template styles itself with prefixed classes and the `dh-*` tokens (`dh:bg-dh-card`, see [Theme](#-theme)); a class
> without the prefix, or that no bundle template uses, such as the 7.x `bg-slate-50` or `text-indigo-600`, has no
> style. An overridden page of `Audit/` keeps the `<div data-dh-auditor-viewer>` element that wraps the content of
> its `dh_auditor_content` block: the reset of the viewer applies under it.

### Custom Layout

For an EasyAdmin dashboard, see [EasyAdmin](easyadmin.md): no template to write. For any other layout:

```twig
{# templates/bundles/DHAuditorBundle/layout.html.twig #}
{% extends 'base.html.twig' %}

{% block stylesheets %}
    {{ parent() }}
    {# the viewer, with its own reset, bounded to its content: the rest of your page is left as it is #}
    <link rel="stylesheet" href="{{ asset('bundles/dhauditor/app.css') }}">
    {# behaviours of the viewer (theme, sort, filters, technical mode, copy, older actions); loaded without defer so
       that the theme applies before the first paint #}
    <script src="{{ asset('bundles/dhauditor/viewer.js') }}"></script>
{% endblock %}

{% block body %}
    <div class="container">
        {% block dh_auditor_content %}{% endblock %}
    </div>
{% endblock %}
```

`bundles/dhauditor/app.css` holds the `dh:` classes of the viewer, its tokens and its controls. It may come before
or after the stylesheets of your application, which keeps its own classes, theme and font: the sans-serif text of the
viewer is the one of your page, only its code and a few signs use the stacks of the `--dh-font-mono` and
`--dh-font-sans` variables (`:root { --dh-font-sans: var(--font-sans); }` to change the latter). It does not reset
your page either: its reset, the one of Tailwind (Preflight) cut down to what the templates need, only reaches the
content of the pages of the viewer, under a `data-dh-auditor-viewer` element, so that the viewer looks the same with
or without a reset of your own. The layout of the bundle adds `bundles/dhauditor/preflight.css`, the whole Preflight
of Tailwind; a layout that extends yours does not need it.

> [!WARNING]
> The rules of the viewer sit in the cascade layers of Tailwind (`base`, `components`, `utilities`). A rule of your
> application outside any layer (Bootstrap, plain CSS such as `select { padding: … }`) wins over all of them on the
> elements it matches, whatever the order of the stylesheets. Put such rules in a layer, or scope them out of the
> viewer. An application that compiles the viewer itself (see [Styling](../customization/histories.md#styling))
> does not load `app.css` as well.

### Template Blocks

| Block                | Description                          | Available in                     |
|----------------------|--------------------------------------|----------------------------------|
| `title`              | Page title                           | All pages                        |
| `stylesheets`        | CSS includes                         | All pages                        |
| `dh_auditor_content` | Main content area                    | All pages                        |
| `dh_auditor_header`  | Sub-header with back link & filters  | Entity stream, revisions, comparison |
| `dh_auditor_pager`   | Pagination (empty in the entity stream, which loads older actions below) | Entity stream, revisions |
| `dh_auditor_integrity` | Integrity panel of a chained entity | Entity stream |
| `javascripts`        | JavaScript includes                  | All pages                        |      

## 📦 Assets

Install assets:

```bash
bin/console assets:install
```

Assets are installed to `public/bundles/dhauditor/`: `app.css` (the viewer), `preflight.css` (the reset of
Tailwind, loaded by the layout of the bundle only) and `viewer.js` (its behaviours).

## 🌍 Translations

Available translations:

| Language   | Code |
|------------|------|
| English    | `en` |
| French     | `fr` |
| German     | `de` |
| Spanish    | `es` |
| Italian    | `it` |
| Dutch      | `nl` |
| Russian    | `ru` |
| Ukrainian  | `uk` |
| Estonian   | `et` |

The viewer uses your application's locale automatically.

## 🚫 Disabling the Viewer

```yaml
dh_auditor:
    providers:
        doctrine:
            viewer: false
```

Routes are not registered, `/audit` returns 404. While auditor itself is disabled (`dh_auditor.enabled: false`, or
`Configuration::disable()` at runtime), the viewer and the export both return 404.

---

## 🚀 Next Steps

- 🛡️ [Role Checker](../customization/role-checker.md) - Access control
- ⚙️ [Configuration](../configuration/index.md) - All options
