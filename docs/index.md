---
id: index
title: Introduction
slug: /
description: Overview of auditor-bundle, the Symfony bundle that records Doctrine ORM entity changes in audit tables, with its features and version compatibility.
---

# auditor-bundle

> **Symfony integration for the auditor library**

[![Latest Stable Version](https://poser.pugx.org/damienharper/auditor-bundle/v/stable)](https://packagist.org/packages/damienharper/auditor-bundle)
[![License](https://poser.pugx.org/damienharper/auditor-bundle/license)](https://packagist.org/packages/damienharper/auditor-bundle)
[![Total Downloads](https://poser.pugx.org/damienharper/auditor-bundle/downloads)](https://packagist.org/packages/damienharper/auditor-bundle)

## What is auditor-bundle?

**auditor-bundle** integrates the [auditor](https://github.com/DamienHarper/auditor) library into Symfony applications. It provides automatic service configuration, a web interface for browsing audits, and seamless integration with Symfony's security system.

### ✨ Key Features

- 🔌 **Automatic wiring** - Services are automatically configured via Symfony's DI
- 🔒 **Security integration** - Uses Symfony's security for user tracking and access control
- 🌐 **Built-in viewer** - Web interface at `/audit` telling each action as a readable phrase, compare revisions, link to it from your pages
- 📜 **Histories across entities** - The history of a business object and of the entities attached to it, in the viewer or in your own pages (`<twig:DhAuditor:History>`)
- ↩️ **Reverts** - Put back everything an action changed, from the viewer (opt-in `viewer.revert_role`) or with `audit:revert`
- 📤 **Export** - Stream audit entries as NDJSON, JSON or CSV (`/audit/export`)
- 🕵️ **Access log** - Tell who read or exported the audit: one Monolog line per viewer or export request, without filter values (opt-in `viewer.access_log`)
- 🛡️ **IP anonymization** - Record anonymized client IPs (`anonymize_ip`)
- 🤖 **MCP server** - Let AI assistants read the audit log, read-only, over stdio (`audit:mcp`) or HTTP
- 🧭 **Blame contexts** - Record how a change was made (console command, Messenger message, AI agent, import…)
- 🗑️ **Scheduled retention** - Prune old audit entries with Symfony Scheduler
- 🔗 **Verifiable integrity** - Hash chain and signed checkpoints, sealed on a schedule, checked by `audit:verify` (opt-in)
- 🖥️ **Console support** - Tracks changes made via console commands
- 🌍 **Internationalization** - Translations for 9 languages
- ⚙️ **YAML configuration** - Simple configuration via `dh_auditor.yaml`
- 📦 **Extra Data** - Attach custom contextual data to audit entries via event listeners
- 🩺 **Diagnosis** - Find out why a change is not audited: `audit:doctor` command, panel in the Symfony profiler
- 🧪 **Test assertions** - Assert in your application tests what the audit recorded (`AuditAssertionsTrait`)

## 🏗️ Architecture Overview

The bundle bridges auditor with Symfony:

```mermaid
flowchart TB
    subgraph SYMFONY["Symfony Application"]
        direction TB
    end

    subgraph BUNDLE["auditor-bundle"]
        direction TB

        subgraph INTEGRATION["Symfony Integration"]
            direction LR
            UP["UserProvider<br>(TokenStorage)"]
            SP["SecurityProvider<br>(RequestStack + FirewallMap)"]
            RC["RoleChecker<br>(AuthorizationChecker)"]
        end

        subgraph VIEWER["ViewerController"]
            VC["Web interface for<br>browsing audit logs"]
        end

        subgraph CONSOLE["ConsoleEventSubscriber"]
            CES["Tracks changes made<br>via console commands"]
        end
    end

    subgraph AUDITOR["auditor"]
        AUD["Core audit library<br>(See auditor documentation)"]
    end

    SYMFONY --> BUNDLE
    BUNDLE --> AUDITOR
```

### 📦 What the Bundle Provides

| Component           | Service ID                     | Description                           |
|---------------------|--------------------------------|---------------------------------------|
| UserProvider        | `dh_auditor.user_provider`     | Gets current user from TokenStorage   |
| SecurityProvider    | `dh_auditor.security_provider` | Gets IP and firewall from Request     |
| RoleChecker         | `dh_auditor.role_checker`      | Checks access via Security component  |
| ConsoleUserProvider | (internal)                     | Tracks console command as user        |
| ViewerController    | (internal)                     | Web UI for audit logs                 |
| RoutingLoader       | (internal)                     | Loads viewer routes                   |
| ViewerAccessListener | (internal)                    | Access log of the viewer (opt-in)     |

## 📋 Version Compatibility

| Version | Status                      | Requirements                                                         |
|:--------|:----------------------------|:---------------------------------------------------------------------|
| 8.x     | Active development 🚀       | PHP >= 8.4, Symfony 7.4 or >= 8.1, Doctrine DBAL >= 4.6, Doctrine ORM >= 3.7 |
| 7.x     | Bug and security fixes      | PHP >= 8.4, Symfony >= 8.1, Doctrine DBAL >= 4.3, Doctrine ORM >= 3.2|
| 6.x     | End of Life                 | PHP >= 8.2, Symfony >= 5.4                                           |

## 🚀 Quick Links

- 📥 [Installation Guide](getting-started/installation.md)
- 🚀 [Quick Start](getting-started/quick-start.md)
- ⚙️ [Configuration Reference](configuration/index.md)
- 🔧 [Customization](customization/index.md)
- 👁️ [Audit Viewer](viewer/index.md)
- 🤖 [MCP Server](mcp/index.md)
- 🧹 [Retention](maintenance/retention.md), [Snapshots](maintenance/snapshots.md), [Export](maintenance/export.md) and [Integrity](maintenance/integrity.md)
- 🧪 [Testing](testing.md)
- ⬆️ [Upgrade Guides](upgrade/index.md)

## 🔗 Related Projects

- **[auditor](https://github.com/DamienHarper/auditor)** - The core audit library (required)
- **[auditor-doctrine-provider](https://github.com/DamienHarper/auditor-doctrine-provider)** - The Doctrine ORM provider (required)
- **[auditor-mcp](https://github.com/DamienHarper/auditor-mcp)** - Read-only MCP server of the audit log, for AI assistants (optional)
- **[auditor-bundle-demo](https://github.com/DamienHarper/auditor-bundle-demo)** - A demo application: a Symfony app with its audit trail, histories and viewer

## 📜 License

This bundle is released under the [MIT License](https://opensource.org/licenses/MIT).
