# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project overview

`auditor-bundle` (namespace `DH\AuditorBundle`) integrates the [`damienharper/auditor`](https://github.com/DamienHarper/auditor) audit-log library and its Doctrine provider into Symfony applications: container wiring and configuration (`dh_auditor`), a web audit viewer, an export endpoint, user/security providers, scheduled retention and an activity graph. Active development targets **8.x** on `master` (PHP ≥ 8.4, Symfony ^7.4 or ^8.1, PHPUnit 13). All Doctrine code lives in `auditor-doctrine-provider`.

## auditor family

| Package | Repository | Default branch | Role |
|---|---|---|---|
| `damienharper/auditor` | `DamienHarper/auditor` | `master` | Core: contracts, models, events |
| `damienharper/auditor-doctrine-provider` | `DamienHarper/auditor-doctrine-provider` | `main` | Doctrine ORM provider: change detection, storage, reader, schema |
| `damienharper/auditor-bundle` | `DamienHarper/auditor-bundle` | `master` | Symfony bundle: configuration, viewer, export |

- Dependency order: core → provider → bundle. Downstream packages require the upstream ones at `@dev`, so their CI runs against the upstream default branch.
- A change spanning several packages lands as one PR per repository, in that order; a downstream PR goes green once the upstream one is merged.
- Each repository has its own `CLAUDE.md`, `Makefile` (`wt-*` worktree targets, Docker matrix) and `composer agent-*` scripts.

## Commands

### Run tests locally
```bash
composer test                                  # all tests, no coverage
composer test:coverage                         # with Xdebug coverage
vendor/bin/phpunit --filter=ViewerControllerTest   # single test class
composer setup                                 # composer update + clear tests/App/var/cache
```

### Code quality
```bash
composer cs-fix      # fix style (php-cs-fixer)
composer cs-check    # dry-run style check
composer phpstan     # static analysis (level max)
composer rector      # automated refactorings (rector-check: dry run)
composer qa          # rector + cs-fix + phpstan
```

### Agent commands (token-efficient, silent output)
When running as an AI agent, use these variants instead — they suppress progress bars and
verbose output while still surfacing errors:
```bash
composer agent-cs-fix      # php-cs-fixer --quiet
composer agent-phpstan     # phpstan --no-progress
composer agent-rector      # rector --no-progress-bar
composer agent-test        # phpunit --no-progress
composer agent-qa          # agent-rector + agent-cs-fix + agent-phpstan
```

### Docker matrix (Makefile)
```bash
make tests php=8.5                       # PHPUnit in Docker (PHP 8.4–8.6, Symfony 7.4, 8.1, 8.2); no db option
make tests args='--filter=ViewerControllerTest'
make qa                                  # rector + cs-fix + phpstan in Docker
make build-assets                        # rebuild src/Resources/public/app.css and preflight.css (Tailwind, host PHP)
make help                                # all targets and options
```

### Git worktrees (Makefile)
Parallel work happens in worktrees under `.claude/worktrees/<name>/` (git-ignored), each with its
own `vendor/` and `tools/`. The `wt-*` targets run the `composer agent-*` scripts with the host
PHP (with `intl` and `pdo_sqlite`); `wt=<name>` can be omitted when `make` runs from inside the
worktree.
```bash
make wt-create branch=feature/my-feature   # new branch from the freshly fetched origin/HEAD, then install
make wt-qa wt=feature-my-feature           # composer agent-qa
make wt-test wt=feature-my-feature args='--filter=ViewerControllerTest'
make wt-clean wt=feature-my-feature confirm=yes   # refused while the worktree has uncommitted changes
```
Other targets: `wt-init`, `wt-list`, `wt-exec args=<cmd>`, `wt-phpstan`. The Docker targets also
work from a worktree (`make -C .claude/worktrees/<name> tests`).

### GitHub Actions
In `.github/workflows/`, every action is pinned to a full commit SHA with its version in a comment (`@<sha> # v7.0.1`),
updated by Dependabot after a cooldown of 7 days (security fixes too: GitHub raises no alert for a SHA, update the pin by
hand when one is announced): never a tag nor a branch. The reusable workflow of auditor-docs is pinned the same way and
updated by hand.

## Architecture

### Bundle and configuration

`DHAuditorBundle` (`src/DHAuditorBundle.php`) extends `AbstractBundle`: the `dh_auditor` configuration tree is in `configure()` and the service wiring in `loadExtension()` — there is no `DependencyInjection/Configuration.php` nor Extension class.

- Root keys: `enabled`, `timezone`, `user_provider`, `security_provider`, `anonymize_ip` (wraps the configured security provider, built-in or custom, in `IpAnonymizingSecurityProvider`), `role_checker`, `extra_data_provider`, `mcp`, `providers`.
- `mcp` (off by default, needs `damienharper/auditor-mcp`): `default_limit`, `max_limit`, `max_diff_entries`, `max_value_length`, `expose_ip`, `expose_username`, `expose_extra_data`, `redacted_fields`, `value_search`, `integrity_status`, `http` (`required_role`; needs `symfony/psr-http-message-bridge` and `nyholm/psr7`). Wired in `loadMcp()`: `AuditTools` on the Doctrine `Reader`, `PhraserHistoryDescriber`, `audit:mcp`, `McpController`.
- `providers.doctrine`: `table_prefix`, `table_suffix`, `ignored_columns`, `ignored_columns_resolver` / `root_resolver` / `entity_label_resolver` / `read_scope` (service IDs set by method calls, see `CALLABLE_SERVICE_OPTIONS`), `entities` (with `roles.view`, `retention` and `roots`), `storage_services`, `auditing_services`, `viewer` (off by default; `page_size`, `cache` (keys left out read from the former `activity_graph.cache`), `activity_graph`, `access_log`, `integrity`, `revert_role`, `easyadmin_dashboard`), `retention` (`schedule`, `default_max_age`), `storage_mapper`, `mask_secret` (passed through to the provider, keys `#[Mask(strategy: MaskStrategy::KeyedHash)]`), `integrity` (`enabled`, `signing_key`, `verify_keys`, `checkpoint.schedule`, `timestamp` (`authorities`: URL, `{url, policy, name}` or `{service}`; `trusted_certificates`, `untrusted_certificates`), `anchor` (`path`, `publishers`), `verify` (`schedule`, `from_last_seal`, `record`); a boolean is `enabled` alone; flattened into the provider options `integrity`, `integrity_signing_key`, `integrity_verify_keys`, `integrity_timestamp_*` (authorities as services: `Rfc3161TimestampAuthority` on a `Psr18Client` of `http_client`, set as the argument of the provider configuration), which are refused at the flat level; `NESTED_INTEGRITY_OPTIONS`). The `audit:verify`, `audit:checkpoint`, `audit:integrity:keygen` and `audit:integrity:adopt` commands of the provider are registered.
- The `DoctrineProvider` service is tagged `dh_auditor.provider` and aliased `dh_auditor.provider.doctrine`.

Compiler passes (`src/DependencyInjection/Compiler/`): `DoctrineMiddlewareCompilerPass` adds the auditor DBAL middleware to each auditing connection (it gets a `ServiceClosureArgument` of the provider, which the driver calls at the first statement that may be an `UPDATE`/`DELETE`: a raw SQL statement builds the provider; a DQL one loads metadata, which builds it anyway; with `direct_queries: ignore` for the provider and every entity, the provider then looks no further at the statements; an entity's `direct_queries` is checked at build), `RegisterDoctrineListenersCompilerPass` declares the provider's `DoctrineSubscriber` as a lazy Doctrine listener of those connections (the provider then attaches no listener itself, so flushes made before anything builds it are audited; when an auditing entity manager does not use its DoctrineBundle connection's event manager, the pass logs it and leaves the runtime attachment), `RegisterProvidersCompilerPass` registers the providers on `Auditor`, `RegisterDiffLabelResolversCompilerPass` collects the `DiffLabelResolverInterface` services (service ID = FQCN), `RegisterProfilerCompilerPass` registers the panel of the profiler, `RegisterChangeDescribersCompilerPass` gives `HistoryPhraser` a locator of the `#[AsChangeDescriber]` services, `AttributeAgentToolsCompilerPass` attributes the changes of the AI agents (when `symfony/ai-agent` is installed).

### Key classes

| Class | Path | Purpose |
|---|---|---|
| `ViewerController` | `src/Controller/ViewerController.php` | `/audit` overview, object history (entity stream with id), entity stream, action (transaction route), user actions, revisions, compare |
| `ExportController` | `src/Controller/ExportController.php` | `/audit/export`, streamed ndjson / json / csv |
| `RevertController`, `ActionReverts` | `src/Controller/`, `src/Viewer/` | `/audit/transaction/{hash}/revert` (`viewer.revert_role`, registered and routed only when set): plan, then POST with a CSRF token and the fingerprint of the plan (409 and the new plan when it changed); refused (403) unless the reader sees every entry of the action (`isRevertible()`, the provider's `Reverter` ignores roles and `read_scope`); obstacles told by `ObstacleKind` (`audit.revert.obstacle.*`, a new case needs a text in the 9 locales: `ViewerTranslationsTest`), without the objects of the entities the user may not view; values shown as `***` when the `read_scope` hides a part of the history of the object (`hidesHistory()`) |
| `RoutingLoader` | `src/Routing/RoutingLoader.php` | Loader of type `auditor`; routes only exist when the viewer is enabled, export first |
| `ViewerEventSubscriber` | `src/Event/ViewerEventSubscriber.php` | 404 on the viewer and the export when auditor or the viewer is disabled |
| `ViewerAccessListener` | `src/Event/ViewerAccessListener.php` | Opt-in access log (`viewer.access_log`): request marked at `kernel.request` before the firewall (so `access_control` denials are logged), one line at `kernel.response` with the status (`auditor` channel, `info`); only known query parameters (plus `conflict` from the form of a revert), closed-set values only; impersonator; IP from the security provider. The test app enables it and logs to `Tests\App\Logger\MemoryLogger` (service `logger`); its `access_control` denies `/audit` to `10.9.9.9` |
| `AgentToolbox`, `AgentRunTracker` | `src/Agent/` | Symfony AI (optional): `AttributeAgentToolsCompilerPass` decorates each service tagged `ai.toolbox`, whose tools then run in an `agent` blame context (`BlameContext::agent()`); the tracker gives the run (conversation id) and the enclosing context (tools may run in fibers) from the events of the platform (`ModelRoutingEvent` and `InvocationEvent`, before and after their listeners: the template listener of Symfony AI gives the model a new `MessageBag`, with another id, at each call; then `ResultConvertedEvent`), and from `ToolCallsRequested` when the agent has it (absent from 1.0.0-BETA1: the tests and PHPStan read the copy of `tests/Fixtures/Agent/` until then) |
| `ConsoleEventSubscriber` | `src/Event/ConsoleEventSubscriber.php` | Console user provider during commands |
| `UserProvider`, `ConsoleUserProvider` | `src/User/` | Blame user with its class; the impersonator (switch user) apart |
| `SecurityProvider`, `IpAnonymizingSecurityProvider`, `RoleChecker` | `src/Security/` | Client IP and firewall (anonymized with `anonymize_ip`); per-entity `roles.view` checks |
| `ExtraDataProvider` | `src/ExtraData/ExtraDataProvider.php` | Opt-in `extra_data` (route name only) |
| `PruneAuditLogsHandler`, `RetentionSchedule` | `src/Retention/` | Scheduled pruning through Messenger and Scheduler |
| `SealAuditLogsHandler`, `VerifyAuditLogsHandler`, `IntegritySchedule` | `src/Integrity/` | Scheduled seals (`providers.doctrine.integrity.checkpoint.schedule`, needs `signing_key`): a signed checkpoint of each chained table, then its timestamps (`timestamp.authorities`); scheduled verifications (`verify.schedule`, against `anchor.path` when set): a verification record per table (`verify.record`, a record that cannot be stored fails the run) and a `ChainVerifiedEvent` with it; both on one schedule, logged on the `auditor` channel |
| `CheckpointAnchorListener` | `src/Integrity/` | `CheckpointCreatedEvent` listener copying each checkpoint to `anchor.path` (`NdjsonCheckpointLog`) and the `anchor.publishers` |
| `ActivityGraphProvider`, `RevisionComparator` | `src/Viewer/` | Activity graph, and the cache of the viewer (`viewer.cache`: counts, filter lists, authors), registered with the graph disabled too (`enabled` false); revision compare |
| `DatabaseIdentifier` | `src/Viewer/` | Part of the keys of that cache: the database the entries of an entity are read from (connection parameters, and the current database asked on each call), for an application that switches databases (one per tenant). A value computed from audit entries is cached through `ActivityGraphProvider::rememberPerDatabase()`, never `remember()` alone |
| `ObjectHistory`, `Overview`, `HistoryFilters`, `ActionNavigator`, `ObjectExistence`, `WordDiff` | `src/Viewer/` | Data of the viewer pages: object history by cursor and its filters, recent activity and action counts, previous / next action, "(deleted)" marker, word diff |
| `IntegrityStatuses` | `src/Viewer/` | Integrity of the chained tables for the viewer (`viewer.integrity`, on by default, needs the viewer): the provider `Reader`'s `IntegrityStatusReaderInterface`, nothing verified at page load; badges of the overview and panel of the entity stream (`Audit/helpers/integrity.html.twig`), `sealed` of each row (`sealedAt()`), "late" after 2 runs of `integrity.verify.schedule` gone by without record, the run in progress not counted (`isLate()`); a DBAL failure (verification table not created yet) shows nothing |
| `HistoryRows` | `src/Viewer/` | Rows of a list of actions (phrase, context, "(deleted)" priming), shared by the viewer and the component |
| `AuditAssertionsTrait` | `src/Test/` | Assertions on the audit entries for the tests of the applications (`getAuditEntries()`, `assertAuditCount()`, `assertAuditFieldChanged()`), read without role checks nor `read_scope`, of the given class only with single table inheritance; `KernelTestCase` |
| Twig extensions | `src/Twig/` | `time_ago`, `dh_auditor_is_viewable()`, `dh_auditor_is_diff_leaf()`, `dh_auditor_last_change(s)()`, `dh_auditor_field_label()`, `\|dh_auditor_phrase`, `\|dh_auditor_phrase_text`, `\|dh_auditor_shorten`, `\|dh_auditor_author`, `dh_auditor_object_url()`, `dh_auditor_context()`, `dh_auditor_entity_name()`, `dh_auditor_is_deleted()`, `dh_auditor_history_item()`, `dh_auditor_word_diff()`, `dh_auditor_entity_url()`, `dh_auditor_transaction_url()` (`root:` option), `dh_auditor_user_url()` (null when the viewer is unavailable), `dh_auditor_user_class()` |
| `History` (`<twig:DhAuditor:History>`) | `src/Twig/Component/` | History of an object in the pages of the host app, on `RootQuery`, one page per "older" link (cursor in the query string of the main request); registered only when `symfony/ux-twig-component` is installed |
| `HistoryField`, `HistoryActionFactory` | `src/EasyAdmin/` | EasyAdmin 5 (optional): the History component as a field of the detail page, its actions in `<twig:ea:Timeline>` from EasyAdmin 5.12 on (`EasyAdmin/_timeline.html.twig`, option `OPTION_TIMELINE`; the reset of `viewer.css` leaves out `[data-dh-auditor-timeline]`, except the details inside; `internal:` icons, which an unknown name makes throw), the action opening the history in the viewer (hidden when it cannot be shown to the user). `viewer.easyadmin_dashboard` shows the viewer in a dashboard: `RoutingLoader` adds the route defaults EasyAdmin builds its context from (`EA::ROUTE_CREATED_BY_EASYADMIN`, undocumented by EasyAdmin), and `layout.html.twig` extends `EasyAdmin/layout.html.twig` when the request has that context under a route of the viewer, `standalone_layout.html.twig` otherwise (it also selects the menu item of the viewer and keeps the page in the language menu). Tests in the `easyadmin` environment of the test app (`tests/App/EasyAdmin/`) |
| `HistoryElementInterface`, `SortKey` | `src/History/` | Elements of the host app mixed with the actions of the component, by a sort key comparable with `Entry::getSortKey()` |
| `TranslatedFieldLabelResolver` | `src/History/` | `FieldLabelResolverInterface` service: `dh_auditor_fields` domain, key `FQCN.field`, humanized fallback |
| `HistoryPhraser`, `ValueFormatter` | `src/History/` | A `HistoryItem` told as a `Phrase` of `Fragment`s made of typed parts (`Part/`: text, value, object reference; no HTML), from the `dh_auditor_history` ICU domain or `#[AsChangeDescriber]` services, and its author; raw diff values read through the Doctrine mapping |
| `ObjectUrlResolverInterface`, `ViewerObjectUrlResolver` | `src/History/` | URL of an object reference (default: its history in the viewer, visible with the `view` role, or to all without role checker); rendered by `History/phrase.html.twig` and `History/object_reference.html.twig` |
| `ClearActivityCacheCommand` | `src/Command/` | `audit:cache:clear` |
| `McpServerCommand` | `src/Command/` | `audit:mcp`: MCP server over stdio, reads as the `--user` loaded through `security.user_providers` |
| `McpController`, `PhraserHistoryDescriber` | `src/Controller/`, `src/Mcp/` | `/audit/mcp` (route `dh_auditor_mcp`, own switch `mcp.http`, independent of the viewer): sessionless Streamable HTTP, 401 + `WWW-Authenticate: Bearer` when anonymous, 403 when authenticated without `required_role`; phrases of the MCP results through `HistoryPhraser` |
| `ChangeRecorder`, `AuditorDataCollector`, `TraceMiddleware` | `src/Profiler/` | Auditor panel of the Symfony profiler (`Collector/auditor.html.twig`), registered by `RegisterProfilerCompilerPass` in debug mode with a profiler only. The recorder reads the changes of each flush after the provider's subscriber (every connection), matches them with the `LifecycleEvent`s and settles them at the COMMIT, the ROLLBACK or the ROLLBACK TO SAVEPOINT seen by the middleware (outermost, so that it does not see the audit INSERTs): each `Change` ends with an `Outcome` (`isSuspicious()`: yellow) and the provider's `NotAuditedReason`. Writes outside of a flush on the audited tables are the direct queries (`WriteStatement`); the provider's `DirectQueryEvent` (dispatched before the middleware sees the statement run, kept by connection and SQL until then) tells which ones `direct_queries` audited (`getAuditedDirectWrites()`), and why the others are not; the `profiler_audit` environment of the test app (`DirectQueriesPanelTest`) runs with `direct_queries: audit`. `audit:doctor` (provider) is registered without the Doctrine provider too |

### Templates and assets

- Plain Twig in `src/Resources/views/` (`layout.html.twig`, `standalone_layout.html.twig`, `EasyAdmin/`, `Audit/*.html.twig`, `History/*.html.twig`: one row per action in `History/_row.html.twig`), overridable under `templates/bundles/DHAuditorBundle/`. No Stimulus nor AssetMapper; one optional Twig component (`Component/History.html.twig`), which renders the `History/` row partials outside the viewer: they link through the viewer URL functions, never `path()`.
- Tailwind CSS 4 with the `dh` prefix: every Tailwind class of the templates (macros and class strings included) is written `dh:…` (`dh:hidden dh:sm:inline`, `dh:bg-dh-card`, `dh:group`), so that it never meets the classes of a host application; `ViewerControllerTest::testViewerClassesCarryThePrefix` and `HistoryTest::testClassesCarryThePrefix` fail on an unprefixed class. Sources in `src/Resources/assets/css/`: `viewer.css` (tokens of `theme.css`, `@source` of the views, a reset bounded to `[data-dh-auditor-viewer]` (inside the `dh_auditor_content` block of each `Audit/` page, around its content) and `[data-dh-auditor-history]`, controls, bars; importable by an application), entry points `app.css` (no global Preflight, loadable next to a host stylesheet) and `preflight.css` (loaded by the bundle layout only). The compiled `src/Resources/public/app.css` and `preflight.css` are **committed**: after a template or CSS change that uses new classes, run `make build-assets` and commit them.
- Entries of `direct_queries: audit` (`Entry::isDirect()`): `SQL` badge (`History/_macros.html.twig` `direct()`, in `origin()` and on the compare page), `Phrase::$note` (`note.direct` of `dh_auditor_history`) said after the text of the phrase only.
- JSON deep diffs: templates must use `entry.isDeepDiff(field)` and `dh_auditor_is_diff_leaf(node)`, not key checks. Association links use `dh_auditor_is_viewable()`.

## Testing conventions

### Test structure
- `tests/` mirrors `src/`; the test application is in `tests/App/` (MicroKernel, `KERNEL_CLASS=DH\AuditorBundle\Tests\App\Kernel`), config fixtures in `tests/Fixtures/Resources/config/`.
- `tests/bootstrap.php` clears the test app cache (`cache:clear --no-warmup`) of the `test`, `assertions`, `easyadmin`, `profiler` and `profiler_audit` environments (`BOOTSTRAP_CLEAR_CACHE_ENV` in `phpunit.xml`) before every run.
- Unit tests extend `TestCase`, container tests `KernelTestCase`, HTTP tests `WebTestCase` (`self::createClient()`, `$client->loginUser(new InMemoryUser(…))`), compiler-pass tests `AbstractCompilerPassTestCase`; bundle configuration tests boot a Nyholm `TestKernel`.
- Every test class: `/** @internal */`, `#[Small]`, `final`, assertions through `$this->assert…()`. `createStub()` by default; `createMock()` only in a test that sets an `expects()`.

### Provider fixtures and schema traits
- `DH\Auditor\Tests\` is autoloaded from `vendor/damienharper/auditor-doctrine-provider/tests`: the audited entities are the provider's Blog fixtures (Author, Post, Comment, Tag) and tests reuse its schema traits (`BlogSchemaSetupTrait`, `DefaultSchemaSetupTrait`).
- A test that overrides `setUp()` while using a schema trait must replay the trait steps itself (provider from the container, then `configureEntities()`, `setupEntitySchemas()`, `setupAuditSchemas()`): `parent::setUp()` does not run the trait's `setUp()`.
- Tests always run on SQLite files under `tests/App/var/` (`tests/App/config/packages/doctrine.yaml`): platform-specific behaviour is tested in the provider.
- The `assertions` environment of the test app (`bundles.php`, `when@assertions` in `doctrine.yaml`), booted with `self::bootKernel(['environment' => 'assertions'])` by `tests/Test/`, registers `DAMADoctrineTestBundle` (static connections off unless a test turns them on with `StaticDriver`) and maps the provider's `Inheritance/SingleTable` fixtures and `tests/Fixtures/Assertions/`.
- The `profiler` environment of the test app (`tests/Profiler/`, `ProfilerTestCase`) registers `WebProfilerBundle` and maps `tests/Fixtures/Profiler/`: `Main/` on the audited entity manager, `Other/` on the `audits` one, which is not audited. `profiler_audit` is the same with `direct_queries: audit` (YAML anchors in the config files; `ProfilerTestCase::ENVIRONMENT`).

### Configuration page
`tests/Docs/ConfigurationPageTest.php` fails when an option of `dh_auditor` has no `###` section in its `##` group of `docs/configuration/index.md` (root keys except `providers` under "Global Options"; the options of the Doctrine provider's `Configuration::configureOptions()` plus the doctrine keys `normalizeProvidersConfig()` gives a default to, such as `retention`, under "Doctrine Provider Options") or no line at its level of the Quick Reference (4 spaces for the root, 12 under `providers.doctrine`): document a new option in both.

### `Entry` model
`$entry->type` is a plain string, `$entry->extraData` is already decoded, `$entry->blame` is the decoded blame array with the `username`, `userFqdn`, `userFirewall`, `ip`, `impersonator` and `via` shortcuts (schema v2). See the core `CLAUDE.md` for details.

## Tooling details

- **php-cs-fixer**, **phpstan**, and **rector** each have their own isolated Composer project under `tools/`. Never run them directly via `vendor/bin/` — use the `composer` scripts or the `tools/` paths (`php tools/phpstan/vendor/bin/phpstan …`).
- PHPStan runs at level max on `src/` and `tests/Test/` (the other tests are not analysed; `tests/Test/` covers `AuditAssertionsTrait`, which `src/` does not use); current suppressions are tracked in `phpstan.neon`.
- `rector.php` covers `src/` and `tests/`. Keep the first `__invoke()` parameter of `PruneAuditLogsHandler`, `SealAuditLogsHandler` and `VerifyAuditLogsHandler`: Messenger resolves the message from it (skipped in `rector.php`).
- The Docker targets delete `composer.lock` and reinstall on every run.
