---
description: "Export audit entries of a Symfony application as NDJSON, JSON or CSV, from the viewer's /audit/export endpoint or the audit:export command, with filters and anonymization."
---

# Export

Audit entries can be exported for an audit, an archive or another tool, as NDJSON (one entry per line, recommended
for large exports), JSON or CSV. The export is streamed: it does not load the entries in memory.

## 🌐 From the browser

With the viewer enabled, `/audit/export` downloads the entries the user is allowed to read:

```
/audit/export?entity=App-Entity-Post&format=csv&from=2026-01-01
```

Parameters: `format`, `entity`, `id`, `from` / `to`, `blame_id` and `anonymize`. They, the access rules and
the CSV format are described in [Viewer › Export](../viewer/index.md#-export).

## 🖥️ From the command line

```bash
bin/console audit:export 'App\Entity\Post' --format=csv --from=2026-01-01 --output=posts.csv
bin/console audit:export --format=ndjson --anonymize > audits.ndjson   # every entity, without users nor IPs
```

The command takes the same filters as the endpoint. See the [reference of the command](https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/commands#-auditexport).

## 📄 What an exported entry holds

Each entry is the flat form of an [audit entry](https://damienharper.github.io/auditor-docs/auditor/concepts/entries)
(`Entry::toArray()`): its type, object, transaction, diffs and extra data as JSON, its date, and the blame as flat
fields (`blame_id`, `blame_user`, `blame_user_fqdn`, `blame_user_firewall`, the impersonator, `ip` and
`blame_via`). `anonymize` removes the blame: the user, the impersonator and the IP.

## 🚀 Next Steps

- [Retention](retention.md): clean the entries once exported
