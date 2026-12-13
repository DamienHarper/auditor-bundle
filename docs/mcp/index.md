---
description: "Let AI assistants read the audit log through a read-only MCP server: audit:mcp over stdio, the /audit/mcp endpoint, access control and privacy."
since: "8.2"
---

# MCP Server

> **Let an AI assistant read your audit log, without letting it write anything**

The bundle can run the read-only [Model Context Protocol](https://modelcontextprotocol.io) server of
[`damienharper/auditor-mcp`](https://github.com/DamienHarper/auditor-mcp) on top of the Doctrine provider. An MCP client
(Claude Desktop, Claude Code, an IDE…) can then answer questions such as "who changed the price of this product last
week?" or "what happened to order 42 and its lines?" from your audit tables.

The server reads through the same `Reader` as the viewer: the `view` roles of the entities, the `read_scope` callable and
`#[Mask]` apply, and it never writes.

## 📦 Installation

```bash
composer require damienharper/auditor-mcp
# only for the HTTP endpoint:
composer require symfony/psr-http-message-bridge nyholm/psr7
```

```yaml
# config/packages/dh_auditor.yaml
dh_auditor:
    mcp: true            # registers the audit:mcp command
```

## 📋 Tools

| Tool | What it returns |
|---|---|
| `list_audited_entities` | The audited entities the current user can read |
| `get_entity_history` | The history of one object (`entity`, `id`), and on its first page whether it is deleted now |
| `get_root_history` | The history of a business object and of the entities attached to it (audit roots) |
| `get_transaction` | Every entry written by one flush |
| `search_entries` | Entries across entities: by user, types, changed fields, dates, origin, impersonation, field values, extra data |
| `diff_between` | The net change of each field of an object between two dates, or between two of its actions (`fromTransaction`, `toTransaction`) |
| `count_entries` | The number of entries and actions matching the same filters, per entity and, with `byDay`, by day |

The history and search tools share their filters:

| Filter | Keeps the changes… |
|---|---|
| `types`, `fields`, `userIds` | of these operations, that changed one of these fields, made by these users |
| `since`, `until` | made in the period (ISO 8601, `until` excluded) |
| `origins` | made from `http` (a web request), `console` (a command), `messenger` (a worker) or `system` |
| `anonymous` | made without user |
| `impersonated`, `impersonatorId` | made while a user impersonated another one (switch user), or this one |
| `values` | that changed fields from or to values (`[{"field": "status", "value": "cancelled"}]`, `"side": "old"` for the old value), all must match |
| `extraData` | whose extra data holds these values (`{"route": "app_order_cancel"}`), only with `expose_extra_data` |

Each result holds a text (one readable phrase per action, from the same translations as the viewer) and structured data
(the entries with their `origin`, `has_more`, `next_cursor`). Lists are paged with cursors, most recent first. Entities
can be named by their FQCN or, when it is unique, by their short name.

> [!NOTE]
> The filters on the impersonator, the field values and the extra data need a database with JSON search (MySQL 5.7+,
> MariaDB 10.2.3+, PostgreSQL 9.4+, SQLite 3.38+), like the `fields` filter.

## 🖥️ Local use: `audit:mcp` (stdio)

```bash
bin/console audit:mcp --user=jane@example.com
```

- `--user` (`-u`) is loaded through the user providers of your security configuration, and the server reads as that
  user: entity `view` roles and the read scope see them.
- Without `--user`, only the entities that declare no `view` role can be read.
- The process speaks JSON-RPC on its standard output: logs and errors go to the standard error.

Client configuration (Claude Desktop, Claude Code `.mcp.json`…):

```json
{
    "mcpServers": {
        "audit": {
            "command": "php",
            "args": ["/path/to/project/bin/console", "audit:mcp", "--user=jane@example.com", "--env=prod"]
        }
    }
}
```

> [!WARNING]
> Whoever can run this command can read as any user: keep it for people who already have shell access to the
> application.

## 🌐 Remote use: the HTTP endpoint

```yaml
dh_auditor:
    mcp:
        enabled: true
        http:
            enabled: true
            required_role: ROLE_AUDITOR     # default: IS_AUTHENTICATED
```

The endpoint is `/audit/mcp` (under the prefix of the `type: auditor` route import), whether the viewer is enabled or
not. It uses the Streamable HTTP transport without session, so each request can be served by any PHP worker.

The bundle does not authenticate the client: put the route behind a firewall of your application. The endpoint answers
`401` with `WWW-Authenticate: Bearer` to an anonymous client and `403` to an authenticated user who is not granted
`required_role`; otherwise the server reads as that user. A stateless firewall with an [access token](https://symfony.com/doc/current/security/access_token.html)
fits MCP clients:

```yaml
# config/packages/security.yaml
security:
    firewalls:
        audit_mcp:
            pattern: ^/audit/mcp
            stateless: true
            access_token:
                token_handler: App\Security\McpTokenHandler
        main:
            # ...
    access_control:
        - { path: ^/audit/mcp, roles: ROLE_AUDITOR }
```

```json
{
    "mcpServers": {
        "audit": {
            "type": "http",
            "url": "https://example.com/audit/mcp",
            "headers": { "Authorization": "Bearer <token>" }
        }
    }
}
```

> [!WARNING]
> The endpoint checks no `Origin` nor `Host` header: serve it over HTTPS, behind your firewall, on the hosts you
> trust (`framework.trusted_hosts`).

## 🔒 Privacy options

Audit entries hold personal data. Everything an MCP client reads ends up in a conversation with a model, so the server
returns less than the viewer by default:

```yaml
dh_auditor:
    mcp:
        enabled: true
        default_limit: 20          # entries per page when the client asks for none
        max_limit: 100             # most entries per page
        max_diff_entries: 500      # most entries diff_between reads for one comparison
        max_value_length: 500      # longer strings are truncated (0: never)
        expose_ip: false           # IP address of the blame
        expose_username: true      # false: users are shown as "user #<id>"
        expose_extra_data: false   # extra data of the entries
        redacted_fields:           # values replaced with "[redacted]", the change itself is kept
            - email                            # in every entity
            - App\Entity\User::phone           # in one entity
        value_search: true         # false: the "values" filter is refused
```

Redaction happens before anything reads the entries, so the phrases never leak a redacted value. Fields marked
`#[Mask]` are already masked in the audit tables.

Searching by value tells a value even when it is not returned ("which users had this email?"): the `values` filter is
refused on a redacted field (of any entity searched, its subclasses included), `extraData` unless `expose_extra_data`
is on, and both on a string longer than `max_value_length`. Set
`value_search: false` to refuse every value search.

## 🔌 Without the bundle

`damienharper/auditor-mcp` reads through the core `DH\Auditor\Reader\AuditReaderInterface`: any reader implementing it
(such as the Doctrine provider's `Reader`) can be served by `AuditorMcpServer`. See the README of the package.
