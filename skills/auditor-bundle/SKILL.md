---
name: auditor-bundle
description: Use when adding audit logs or an entity change history to a Symfony application with damienharper/auditor-bundle 8.x (formerly DoctrineAuditBundle), on top of auditor 5.x and auditor-doctrine-provider 2.x. Covers install, the dh_auditor YAML configuration, entity attributes, the audit viewer and its security (roles), custom user, security and role providers, extra data, blame contexts, console commands, the read-only MCP server for AI assistants, audit table schema migrations and asserting audit entries in application tests.
---

# auditor-bundle (Symfony audit logs, 8.x)

`damienharper/auditor-bundle` (namespace `DH\AuditorBundle`, formerly *DoctrineAuditBundle*) records every insert,
update, removal and many-to-many (dis)association of audited Doctrine ORM entities into audit tables
(`<table>_audit` by default), and shows them in a web viewer.

The work is split over three packages; the bundle requires the other two:

| Package | Role |
|---|---|
| `damienharper/auditor` (5.x) | Core: `Auditor`, `Configuration`, attributes (`DH\Auditor\Attribute\*`), `Entry` model, blame, events |
| `damienharper/auditor-doctrine-provider` (2.x) | `DoctrineProvider`: change detection, audit tables, `Reader`, `audit:*` commands |
| `damienharper/auditor-bundle` (8.x) | Symfony wiring (`dh_auditor` config), user/security/role providers from Symfony Security, viewer at `/audit`, export, console and Messenger blame, scheduled retention, Twig helpers |

Full documentation: https://damienharper.github.io/auditor-docs/auditor-bundle

## 1. Check the versions first

Run `composer show damienharper/auditor-bundle` (or read `composer.lock`). This skill describes **8.x**.

| auditor-bundle | auditor | auditor-doctrine-provider | PHP | Symfony | Doctrine |
|---|---|---|---|---|---|
| 8.x | 5.x | 2.x | >= 8.4, `ext-intl` | 7.4 (since 8.5) or >= 8.1 | DBAL >= 4.6, ORM >= 3.7, DoctrineBundle 3 |
| 7.x | 4.x (>= 4.4 since 7.3) | 1.x (>= 1.4 since 7.3) | >= 8.4, `ext-intl` | >= 8.0 (>= 8.1 since 7.3) | DBAL 4, ORM >= 3.2 |

On 7.x, do not apply 8.x-only features (phrases, histories, `audit:snapshot`, `/audit/export`, schema v2 `blame` JSON)
without upgrading; see "Upgrading" below.

## 2. Install

```bash
composer require damienharper/auditor-bundle
```

- Bundle class: `DH\AuditorBundle\DHAuditorBundle`. Flex adds it to `config/bundles.php`; otherwise add
  `DH\AuditorBundle\DHAuditorBundle::class => ['all' => true]`.
- Viewer routes: make sure `config/routes/dh_auditor.yaml` exists, else create it:

```yaml
dh_auditor:
    resource: "@DHAuditorBundle/Controller/"
    type: auditor
```

- Install the viewer assets (`public/bundles/dhauditor/`): `bin/console assets:install`.
- Create the audit tables, see section 7.

## 3. Configure `config/packages/dh_auditor.yaml`

Real option tree (defaults shown). Only list what you change.

```yaml
dh_auditor:
    enabled: true                                   # global switch
    timezone: 'UTC'                                 # timezone of created_at
    user_provider: 'dh_auditor.user_provider'       # service IDs
    security_provider: 'dh_auditor.security_provider'
    anonymize_ip: false                             # store 192.168.1.0 for 192.168.1.42, whatever the security_provider
    role_checker: 'dh_auditor.role_checker'
    extra_data_provider: ~                          # opt-in, e.g. dh_auditor.extra_data_provider
    providers:
        doctrine:
            table_prefix: ''
            table_suffix: '_audit'
            ignored_columns: []                     # property names ignored on every entity
            ignored_columns_resolver: ~             # service ID: (object $entity): list<string>
            root_resolver: ~                        # service ID, see Histories
            entity_label_resolver: ~                # service ID (EntityLabelResolverInterface)
            mask_secret: ~                          # key of #[Mask(strategy: MaskStrategy::KeyedHash)], 32 bytes min., e.g. '%env(AUDIT_MASK_SECRET)%'
            read_scope: ~                           # service ID: (Query $query, string $entity): void
            storage_services: ['@doctrine.orm.default_entity_manager']
            auditing_services: ['@doctrine.orm.default_entity_manager']
            storage_mapper: ~                       # invokable CLASS name (not a service), needed with several storage services
            utf8_convert: false
            full_snapshot_on_remove: false          # remove entries keep every audited field as "old"
            batch_size: 0                           # > 0: multi-row INSERTs (LifecycleEvent payload then has no "id")
            compression: false                      # MariaDB only: JSON COMPRESSED diffs/extra_data
            skip_disabled_entities: false           # no audit table for entities disabled by configuration
            direct_queries: ignore                  # UPDATE/DELETE/INSERT outside of a flush (DQL, SQL): 'warn' logs (after, if rows changed), 'audit' audits ("direct": true, SQL badge); per entity too: entities.<FQCN>.direct_queries or #[Auditable(directQueries:)]
            direct_queries_max_rows: 1000           # with 'audit': more rows changed = cannot be audited
            direct_queries_unsupported: throw       # with 'audit': 'throw' (UnauditableQueryException) or 'log' (runs unaudited)
            integrity:                              # or just `integrity: true`; hash chain of the audit tables, off by default
                enabled: false
                signing_key: ~                      # base64 Ed25519 secret key of the checkpoints (audit:integrity:keygen), e.g. '%env(AUDIT_SIGNING_KEY)%'
                verify_keys: []                     # public keys of former signing keys
                checkpoint:
                    schedule: ~                     # cron expression sealing the chained tables; needs signing_key
                timestamp:
                    authorities: []                 # RFC 3161 authorities of the seals: URL, {url, policy, name} or {service}
                anchor:
                    path: ~                         # copy of each checkpoint outside the database, created empty once
                    publishers: []                  # other CheckpointPublisherInterface services
                verify:
                    schedule: ~                     # cron expression of the scheduled verification (against anchor.path)
                    from_last_seal: false
                    record: true                    # store a verification record of each table, which the viewer shows
            entities:
                App\Entity\Post: ~                  # audited with defaults
                App\Entity\User:
                    enabled: true
                    ignored_columns: [password]
                    audited_columns: ~              # allowlist; ignoring always wins
                    roles:
                        view: [ROLE_ADMIN]          # who may read these audits (viewer, export, Twig helpers)
                    roots: [company]                # attach entries to the history of another entity
                    retention:
                        max_age: 'P1Y'              # ISO 8601 duration
                        max_entries: ~
                    integrity: ~                    # true / false: chained or not, whatever integrity.enabled
            viewer:                                 # or just `viewer: true`; disabled by default
                enabled: false
                page_size: 50                       # actions per page (the revisions picker counts revisions; also the default limit of <twig:DhAuditor:History>)
                cache: { enabled: true, pool: 'cache.app', ttl: 300 } # action counts, filter lists, graph; `false` = always live
                activity_graph:
                    enabled: true
                    days: 30                        # 1..30
                    layout: 'bottom'                # 'bottom' or 'inline'
                easyadmin_dashboard: ~              # EasyAdmin dashboard controller class that shows the viewer
                access_log: false                   # log each viewer / export request (Monolog channel "auditor", info)
                revert_role: ~                      # role that may revert an action from its page (off when null; needs CSRF protection)
                integrity: true                     # state of the chained tables, "Sealed" actions (nothing verified at page load)
            retention:                              # scheduled pruning, disabled unless schedule is set
                schedule: ~                         # cron expression, e.g. '0 3 * * *'
                default_max_age: ~                  # ISO 8601 duration for entities without a policy
```

Rules the container enforces at build time: entity `ignored_columns` / `audited_columns` / `roots` are lists of strings;
entity `retention` only accepts `max_age` / `max_entries`; the four resolver options must be service IDs;
`retention.schedule` must be a valid cron expression and needs `symfony/scheduler` and `dragonmantank/cron-expression`
(then run `bin/console messenger:consume scheduler_dh_auditor_retention`). `integrity.checkpoint.schedule` needs a
`signing_key` and the same packages (`messenger:consume scheduler_dh_auditor_integrity`); the flat provider keys
`integrity_signing_key` / `integrity_verify_keys` are refused, use the `integrity` block.

Reference: https://damienharper.github.io/auditor-docs/auditor-bundle/configuration ·
multi-database storage: https://damienharper.github.io/auditor-docs/auditor-bundle/configuration/storage

## 4. Mark entities with attributes (alternative or complement to YAML)

```php
use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\AuditRoot;
use DH\Auditor\Attribute\DiffLabel;
use DH\Auditor\Attribute\Ignore;
use DH\Auditor\Attribute\Mask;
use DH\Auditor\Attribute\Security;
use DH\Auditor\Masking\MaskStrategy;

#[ORM\Entity]
#[Auditable(maxAge: 'P1Y')]                  // enabled: true by default; maxAge / maxEntries = retention
#[Security(view: ['ROLE_ADMIN', 'ROLE_AUDITOR'])] // any of these roles
#[AuditRoot('company')]                      // repeatable, dotted property path
#[Ignore(field: 'legacyField')]              // class-level form of #[Ignore] (also #[DiffLabel(..., field: ...)])
class User
{
    #[ORM\Column]
    #[Ignore]
    private ?string $password = null;

    #[ORM\Column]
    #[Mask(strategy: MaskStrategy::KeyedHash)]  // change shown in the viewer as a hash; needs mask_secret
    private string $email = '';                 // plain #[Mask]: shown as "***"

    #[ORM\Column]
    #[DiffLabel(resolver: CategoryLabelResolver::class)] // class implementing DH\Auditor\Contract\DiffLabelResolverInterface
    private int $categoryId;
}
```

- `#[Auditable]` alone is enough: the entity need not be listed in YAML.
- Combination: YAML `enabled: false` disables an `#[Auditable]` entity, but YAML `enabled: true` never re-enables
  `#[Auditable(enabled: false)]`; `#[Ignore]` adds to `ignored_columns`; YAML `roles` override `#[Security]` scope by
  scope; YAML `retention` overrides `maxAge` / `maxEntries` key by key; YAML `roots` add to `#[AuditRoot]`.
- Diff label resolvers are autoconfigured services (service ID = FQCN).
- `#[Mask]` keeps a change without its values (unlike `#[Ignore]`); it cannot go on an identifier or a collection.
  The entity label (`__toString()` or `entity_label_resolver`) is shown in clear: never build it from a masked field.

Docs: https://damienharper.github.io/auditor-docs/auditor-bundle/configuration/attributes ·
https://damienharper.github.io/auditor-docs/auditor-bundle/customization/diff-label-resolvers

## 5. The viewer and its security

Enable it with `providers.doctrine.viewer: true` (it is off by default; when off, no route is registered and
`/audit` is a 404). The routes (export first, so `/audit/export` wins over `/audit/{entity}`):

| Route name | Path |
|---|---|
| `dh_auditor_export` | `/audit/export` (`format`: ndjson, json or csv; `entity`, `id`, `from`, `to`, `blame_id`, `anonymize=1`) |
| `dh_auditor_list_audits` | `/audit` |
| `dh_auditor_show_transaction_stream` | `/audit/transaction/{hash}` |
| `dh_auditor_show_user_stream` | `/audit/user/{id}` |
| `dh_auditor_show_entity_stream` | `/audit/{entity}/{id?}` (entity as `App-Entity-Post`) |
| `dh_auditor_select_revisions` | `/audit/{entity}/{id}/revisions` |
| `dh_auditor_compare_revisions` | `/audit/{entity}/{id}/compare` |

Secure it in two layers:

1. **The bundle requires no role for `/audit` itself.** Always restrict the path in `config/packages/security.yaml`:
   ```yaml
   security:
       access_control:
           - { path: ^/audit, roles: ROLE_ADMIN }    # with `prefix: /admin` on the route import: ^/admin/audit
   ```
2. **Per entity**: `roles.view` (YAML) or `#[Security(view: [...])]`. The default `RoleChecker` grants access when no
   `view` roles are set, denies it when roles are set and no user is authenticated, and otherwise requires any one
   of the roles. The same check filters the viewer, `/audit/export`, `dh_auditor_last_change()` and the History
   component.

Reverting an action from the viewer: `viewer.revert_role: ROLE_…` adds a button to the page of an action, for the users who
have that role and see every entry of the action (`view` roles, `read_scope`). The plan is shown before it is confirmed
(POST with a CSRF token). From a terminal: `audit:revert`, which checks no role.

Who read or exported the audit: `viewer.access_log: true` logs one line per viewer / export request (`auditor` channel,
`info`): route and its parameters, the query parameters the viewer reads (filter values replaced with `***`), status
code (denials by `access_control` or `view` roles included), user identifier and impersonator, client IP from the
`security_provider` (anonymized with `anonymize_ip`). It is a Monolog log, not an audit of reads.

Link to the viewer from your pages instead of building route parameters: Twig `dh_auditor_entity_url(post)`,
`dh_auditor_transaction_url(entry.transactionId)`, `dh_auditor_user_url(entry.userId)` (they return `null` when the
viewer cannot show the page, or for an anonymous entry; combine with `dh_auditor_is_viewable(post)` for access), or
the autowirable `DH\AuditorBundle\Viewer\AuditViewerUrlGenerator` service. Override templates under
`templates/bundles/DHAuditorBundle/`: their Tailwind classes carry the `dh:` prefix and use the `dh-*` design tokens
(`dh:bg-dh-card`). The precompiled `app.css` only holds the `dh:` classes the bundle templates use: a class they do not
use (`dh:bg-red-500`) has no style, and unprefixed or 7.x classes neither. Keep the `<div data-dh-auditor-viewer>`
wrapper of an overridden `Audit/` page (the viewer reset only reaches inside it). A custom `layout.html.twig` that
extends your own base must load `bundles/dhauditor/app.css` and `bundles/dhauditor/viewer.js` (without `defer`) and
render the `dh_auditor_content` block; CSS of your application outside any `@layer` (Bootstrap…) wins over the
viewer's. The viewer has no inline script (`bundles/dhauditor/viewer.js`), so it works
under a strict CSP once assets are installed.

To show a history inside your own pages: `composer require symfony/ux-twig-component`, then
`<twig:DhAuditor:History :subject="post" />`, and load `{{ asset('bundles/dhauditor/app.css') }}` on that page (its
classes are `dh:`-prefixed and its reset stays inside the component). Options: `limit` (default `page_size`) counts **actions** per page,
except with a `grouper` that has a key of its own (an action may then span several transactions): it then counts
entries, more when needed to keep the last action whole. Also `with` (your own `HistoryElementInterface` elements,
sorted with `SortKey::of()`, rendered by the `element` block or their `__toString()`), `attached`, `details` (`true`
or a role), `sealed` (mark the sealed actions, off by default), `after` (cursor), `cursorParameter` (default `dh_auditor_after`; give two components on one page their
own). Dark values apply under a `dark` class on an ancestor; wrap it in a `<turbo-frame>` to load older actions in
place.

With EasyAdmin 5 (`easycorp/easyadmin-bundle`): `viewer.easyadmin_dashboard: App\Controller\Admin\DashboardController`
shows the viewer pages in that dashboard (menu item:
`MenuItem::linkToUrl('Audit log', 'fa fa-clock-rotate-left', $this->generateUrl('dh_auditor_list_audits'))`). In a CRUD
controller, `yield DH\AuditorBundle\EasyAdmin\HistoryField::new()` shows the history on the detail page (`setLimit()`,
`showAttached()`, `showDetails()`; rendered with `<twig:ea:Timeline>` from EasyAdmin 5.12 on, template
`EasyAdmin/_timeline.html.twig`), and the autowirable `DH\AuditorBundle\EasyAdmin\HistoryActionFactory` creates the
action opening it in the viewer (`$actions->add(Crud::PAGE_INDEX, $this->historyActionFactory->create())`). The viewer
routes stay outside the paths of the dashboard unless the route import has a `prefix`: secure them too.

Phrases and labels: field and entity labels come from the `dh_auditor_fields` translation domain, phrases from
`dh_auditor_history` (ICU, `+intl-icu` files); customize them with `#[AsChangeDescriber]` services,
`AuthorNameResolverInterface` and `ObjectUrlResolverInterface`. In Twig: `item|dh_auditor_author`,
`item|dh_auditor_phrase` (`|dh_auditor_phrase_text` without markup), `dh_auditor_last_change(object, 'field')`,
`dh_auditor_field_label(object, 'field')`.

Docs: https://damienharper.github.io/auditor-docs/auditor-bundle/viewer ·
https://damienharper.github.io/auditor-docs/auditor-bundle/customization/histories

## 6. Customize who, where and what extra

All three are invokable services referenced by ID in `dh_auditor.yaml`. Defaults: `dh_auditor.user_provider`
(Symfony token user: `getId()` if present, `getUserIdentifier()`, its class, and the impersonator on switch user),
`dh_auditor.security_provider` (`[client IP, firewall name]`; with `anonymize_ip: true` the IP it returns, from a
custom provider too, is stored through `IpUtils::anonymize()`), `dh_auditor.role_checker`. During a console command
(`messenger:consume` included) the user provider is replaced by the console one
(`DH\AuditorBundle\User\ConsoleUserProviderInterface`, decoratable) and restored when the command ends.

```php
use DH\Auditor\User\User;
use DH\Auditor\User\UserInterface;
use DH\Auditor\User\UserProviderInterface;

final readonly class ApiUserProvider implements UserProviderInterface
{
    public function __construct(private ApiTokenManager $tokens) {}

    public function __invoke(): ?UserInterface
    {
        $token = $this->tokens->getCurrentToken();

        return null === $token ? null : new User($token->getClientId(), 'API: '.$token->getClientName(), ApiClient::class); // 3rd: user class (user_fqdn)
    }
}
```

```php
use DH\Auditor\Security\SecurityProviderInterface;   // __invoke(): array  -> [?string $ip, ?string $firewall]
use DH\Auditor\Security\RoleCheckerInterface;        // __invoke(string $entity, string $scope): bool  ($scope is 'view')
```

```yaml
dh_auditor:
    user_provider: App\Audit\ApiUserProvider
    security_provider: App\Audit\ProxyAwareSecurityProvider
    role_checker: App\Audit\AuditRoleChecker
    extra_data_provider: dh_auditor.extra_data_provider   # built-in: {"route": "<route name>"} during HTTP requests
```

Extra data per entity: a `LifecycleEvent` listener that sets `$payload['extra_data']` to a **JSON string** (an
`extra_data_provider` returns a plain `?array` instead):

```php
use DH\Auditor\Event\LifecycleEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(event: LifecycleEvent::class, priority: 10)]
final class OrderAuditExtraData
{
    public function __invoke(LifecycleEvent $event): void
    {
        $payload = $event->getPayload();
        if (Order::class !== $payload['entity'] || null === $event->entity) {
            return;
        }
        $existing = null !== $payload['extra_data'] ? json_decode($payload['extra_data'], true, 512, JSON_THROW_ON_ERROR) : [];
        $payload['extra_data'] = json_encode([...$existing, 'channel' => $event->entity->getChannel()], JSON_THROW_ON_ERROR); // keep the extra_data_provider's keys
        $event->setPayload($payload);
    }
}
```

Blame context ("how" a change was made, stored in the `via` key of the `blame` JSON):

- console commands are blamed automatically: user = command name, `via` = `console`;
- Messenger: add the `dh_auditor.messenger.blame_context_middleware` middleware to your buses so a worker blames the
  user who dispatched the message;
- Symfony AI: the changes made by the tools of an agent get `via` = `agent` (its name, the tool, the call, the
  conversation) automatically; the person it acts for stays the blamed user;
- your code: inject `DH\Auditor\Blame\BlameContextStack` and wrap the work in
  `$stack->run(new BlameContext('import', 'Batch #42'), fn () => $em->flush())`.

Other services: `DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader` (autowirable; `createQuery()`,
`createRootQuery()`), `DH\Auditor\Provider\Doctrine\DoctrineProvider` (alias `dh_auditor.provider.doctrine`,
or an argument `DH\Auditor\Provider\ProviderInterface $doctrineProvider`), `DH\Auditor\Auditor`. Custom providers: tag a service `dh_auditor.provider`.

Docs: https://damienharper.github.io/auditor-docs/auditor-bundle/customization (user-provider, security-provider,
role-checker, extra-data, blame-context, custom-provider)

## 7. Audit tables and console commands

Audit tables are added to the Doctrine schema of the storage entity manager, so the usual tools create them:

```bash
bin/console doctrine:migrations:diff && bin/console doctrine:migrations:migrate   # recommended
bin/console audit:schema:update --dump-sql    # preview the audit tables only
bin/console audit:schema:update --force       # needed with separate storage databases
```

| Command | Use |
|---|---|
| `audit:schema:update` | Create/update audit tables (`--dump-sql`, `--force`); refuses legacy v1 tables |
| `audit:schema:migrate` | Convert 7.x (schema v1) audit tables to v2 (`--dump-sql`, `--force`, `--convert-all`) |
| `audit:doctor` | Tell why changes are not audited, whole setup or one entity (`entity` argument: FQCN or unique short name), read only; exits 1 on an error or when the given entity is not audited. Run it first when an entry is missing (in debug mode, the Auditor panel of the profiler tells it per request, direct queries audited by `direct_queries: audit` listed apart) |
| `audit:clean` | Delete old entries (`keep` argument, ISO 8601 interval, default `P12M`; entity `max_age` policies win; `--dry-run`, `--include`, `--exclude`, `--date`, `--no-confirm`) |
| `audit:export` | Export entries (`entity` argument, `--format`, `--id`, `--from`, `--to`, `--blame-id`, `--anonymize`, `--output`) |
| `audit:revert` | Revert whole actions (transaction ids, or `--agent-run` for everything a run of an AI agent changed): `--dry-run`, `--conflict=refuse\|skip\|overwrite`, `--no-confirm` |
| `audit:snapshot` | Write a snapshot `insert` entry for existing rows when auditing is added to a populated database (`entities` argument or `--all`, `--batch-size`, `--dry-run`; skips entities that already have a history unless `--force`) |
| `audit:roots:rebuild` | Rebuild the audit root index after adding `roots` / `#[AuditRoot]` (`--entity`, `--dry-run`); run `audit:schema:update --force` first (it creates the `audit_root` table) |
| `audit:verify` | Verify the chained audit tables (`entities` argument, `--from-last-seal`, `--anchor=<path>`, `--format=json`) and store a verification record of each (`--no-record`: none, needed where only the verify keys are); exits 1 on a finding |
| `audit:checkpoint` | Seal each chained table with a checkpoint signed by `integrity.signing_key` (schedule it, or use `integrity.checkpoint.schedule`) |
| `audit:integrity:keygen` | Print a new Ed25519 key pair (needs `ext-sodium`); stores nothing |
| `audit:integrity:adopt` | Chain the entries written before `integrity` was enabled (`entities`, `--batch-size`, `--seal`, `--dry-run`, `--abandon`) |
| `audit:cache:clear` | Clear the viewer cache (`--entity=FQCN`) |
| `audit:mcp` | Read-only MCP server over stdio for AI assistants (`--user=<identifier>`: reads as that user; without it, only entities with no `view` role). Needs `dh_auditor.mcp: true` and `damienharper/auditor-mcp` |

MCP server (opt-in): `dh_auditor.mcp` takes `expose_ip` (false), `expose_username` (true), `expose_extra_data` (false),
`redacted_fields` (`email` or `App\Entity\User::phone`; not searchable by value), `value_search` (true),
`integrity_status` (true: `get_integrity_status`, whole-table counts whatever the `read_scope`), page limits,
and `http: {enabled: true, required_role: ...}` for the `/audit/mcp` endpoint (needs `symfony/psr-http-message-bridge` and `nyholm/psr7`; put it behind a firewall of
the app, e.g. a stateless `access_token` one). Docs: https://damienharper.github.io/auditor-docs/auditor-bundle/mcp

## 8. Assert the audit in application tests

`DH\AuditorBundle\Test\AuditAssertionsTrait`, in a `KernelTestCase` or `WebTestCase` (it reads the reader from
`static::getContainer()`), reads the audit tables without role checks nor `read_scope`, so no logged-in user is needed:

```php
use DH\AuditorBundle\Test\AuditAssertionsTrait;

final class RenameUserTest extends KernelTestCase
{
    use AuditAssertionsTrait;

    public function testRename(): void
    {
        // ... rename user 42 from "John" to "Jane" and flush

        $this->assertAuditCount(1, User::class, 42, 'update');
        $this->assertAuditFieldChanged(User::class, 42, 'name', 'John', 'Jane');
        $entries = self::getAuditEntries(User::class, 42); // list<Entry>, most recent first
    }
}
```

- Assert after the flush: entries are written when the transaction commits. With DAMA DoctrineTestBundle (test
  wrapped in a never-committed transaction) the entries are still seen.
- Values are compared as stored in the diff: a `#[DiffLabel]` value is `['label' => …, 'value' => …]` (keys in any
  order), a `#[Mask]` value is masked, a date is a string. A JSON field recorded as a deep diff has no old/new: read it
  with `getAuditEntries()`.
- With single table inheritance, only the entries of the given class are read.

## 9. Upgrading

- **From 7.x to 8.x**: follow https://damienharper.github.io/auditor-docs/auditor-bundle/upgrade/v8 in order. Back up
  the audit tables, stop writes, `composer require damienharper/auditor-bundle:^8.0 -W`, then
  `bin/console audit:schema:migrate --force --convert-all` **before** any `doctrine:schema:update` or migration
  touching audit tables (they would drop the legacy columns unconverted), then `audit:schema:update --force`.
  Code changes: `$entry->transactionHash` → `$entry->transactionId`; the deprecated 4.x attribute aliases
  `DH\Auditor\Provider\Doctrine\Auditing\Attribute\{Auditable,Ignore,Security}` are gone, import
  `DH\Auditor\Attribute\*`; `NeedsConversionToAuditableType` is now
  `DH\Auditor\Provider\Doctrine\Transaction\NeedsConversionToAuditableType`; viewer templates overridden from 7.x
  must be rewritten. Behaviour changes: an audit entry that cannot be written now fails the flush (the transaction is
  rolled back), `extra_data_provider` is called once per flush, YAML `ignored_columns` apply to `#[Auditable]`
  entities, `page_size` counts actions, and the history of an object takes new query parameters (`what`, `who`,
  `when`, `after`).
- **From 6.x on Symfony 7.4**: go directly to 8.x (>= 8.5), 7.x needs Symfony 8. Follow
  https://damienharper.github.io/auditor-docs/auditor-bundle/upgrade/symfony-7-4. First move to PHP 8.4, DoctrineBundle 3,
  ORM 3.7 and DBAL 4.6 while still on 6.3 (it supports them), then `composer require damienharper/auditor-bundle:^8.5 -W`,
  replace `DH\Auditor\Provider\Doctrine\Auditing\Annotation\*` with `DH\Auditor\Attribute\*` (PHP silently ignores the
  former attributes; `audit:schema:migrate` refuses to start while an entity has them), apply the code changes of 7.0 and
  8.0, then the same sequence as from 7.x.
- **From DoctrineAuditBundle** (`DH\DoctrineAuditBundle`, the former name of this package): there is no direct path. Upgrade one
  major at a time: no single guide covers the path; start from the frozen notes at
  https://damienharper.github.io/auditor-docs/auditor-bundle/6.x/upgrading and
  https://damienharper.github.io/auditor-docs/auditor/3.x/upgrading, then `UPGRADE-7.0.md` and `UPGRADE-8.0.md`, ending
  with `DH\AuditorBundle\DHAuditorBundle`, the `dh_auditor` configuration root and the `DH\Auditor\Attribute\*`
  attributes (annotations are not supported).

## Common mistakes

- Turning `integrity` on without running the schema update (`hash` / `previous_hash` columns, `audit_chain`,
  `audit_checkpoint` and `audit_verification` tables), or on PostgreSQL / MariaDB 11.6+ in REPEATABLE READ (READ COMMITTED needed), or with
  an audit table stored on another connection than its entity (refused), or two storages with a chained audit table of
  the same name (refused). Turning it off for a chained table is
  refused by the schema update. Docs: https://damienharper.github.io/auditor-docs/auditor-bundle/maintenance/integrity
- Leaving `/audit` without an `access_control` rule: per-entity roles only apply to entities that declare them.
- Expecting the viewer without `viewer: true`, without the `type: auditor` route import, or without
  `assets:install`.
- Configuring an entity managed by an entity manager missing from `auditing_services`: nothing is audited.
- Using an `#[Auditable]` entity without creating its audit table (flush fails on a missing table).
- Running `doctrine:schema:update` / a migration on 7.x audit tables before `audit:schema:migrate --convert-all`.
- Setting `extra_data` to an array in a `LifecycleEvent` listener (must be a JSON string or `null`), or writing to
  the audited entity manager inside that listener (it runs while the entries are written, at the commit).
- Giving `storage_mapper` a service ID: it is an invokable class name.
- Setting `batch_size` while a listener reads `$payload['id']`.
- Symfony user classes without `getId()`: entries get an empty `blame_id` and no user page in the viewer.
- Importing `DH\Auditor\Provider\Doctrine\Auditing\Attribute\{Auditable,Ignore,Security}` or `DH\DoctrineAuditBundle\*` classes: they no longer
  exist in 8.x.
- Expecting scheduled pruning without `retention.schedule`, `symfony/scheduler` + `symfony/messenger` +
  `dragonmantank/cron-expression`, and a running `messenger:consume scheduler_dh_auditor_retention`.
