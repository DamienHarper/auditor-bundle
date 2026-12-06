---
description: "Overview of the customizable services of auditor-bundle: user provider, security provider, role checker, console user tracking and other extension points."
---

# Customization

> **Customize the bundle's providers for your specific needs**

This section covers how to customize the bundle's providers.

## 📋 Overview

The bundle uses three providers that can be customized:

| Provider          | Purpose                              | Default Service                  |
|-------------------|--------------------------------------|----------------------------------|
| User Provider     | Returns current user information     | `dh_auditor.user_provider`       |
| Security Provider | Returns IP address and firewall name | `dh_auditor.security_provider`   |
| Role Checker      | Checks if user can view entity audits | `dh_auditor.role_checker`       |         

To record *how* a change was made (an import, a console command, a Messenger message…), see
[Blame Context](blame-context.md).

```mermaid
flowchart LR
    subgraph PROVIDERS["Customizable Providers"]
        direction TB
        UP["👤 UserProvider<br>Who made the change?"]
        SP["🔒 SecurityProvider<br>IP address & context"]
        RC["🛡️ RoleChecker<br>Who can view audits?"]
    end
    
    UP --> AUDIT["Audit Entry"]
    SP --> AUDIT
    RC --> VIEWER["Audit Viewer"]
```

## 📦 Built-in Providers

### UserProvider

The default `UserProvider`:

- ✅ Gets the current user from Symfony's `TokenStorage`
- ✅ Extracts user ID via `getId()` method (if exists)
- ✅ Extracts username via `getUserIdentifier()`
- ✅ Tracks impersonation (switch user) in the `impersonator` key of the blame

### SecurityProvider

The default `SecurityProvider`:

- ✅ Gets client IP from the current `Request`
- ✅ Gets firewall name from `FirewallMap`

With [`anonymize_ip: true`](../configuration/index.md#anonymize_ip), the client IP returned by the security
provider, this one or a custom one, is anonymized (`192.168.1.42` is stored as `192.168.1.0`).

### RoleChecker

The default `RoleChecker`:

- ✅ Uses Symfony's `AuthorizationChecker`
- ✅ Checks roles configured per entity
- ✅ Grants access if no roles configured
- ❌ Denies access when the entity has roles and no user is authenticated

## 🖥️ Console Commands

The bundle automatically switches to `ConsoleUserProvider` during console commands:

- **User ID**: Command name (e.g., `app:import-users`)
- **Username**: Command name

This is handled by `ConsoleEventSubscriber` and requires no configuration.

> [!TIP]
> This allows you to filter audit entries by specific CLI command in the viewer.

## 🤔 When to Customize

### User Provider

- ❌ You don't use Symfony's security component
- 🔧 You need additional user information
- 🔐 You have a custom authentication system

### Security Provider

- 🌐 You're behind a proxy/load balancer
- 📡 You need custom headers for IP detection
- 📝 You want to capture additional context

### Role Checker

- 🔄 You need complex authorization logic
- 🔗 You integrate with an external authorization service
- 🎯 You need entity-specific or context-aware access control

---

## 📚 Customization Guides

- 👤 [User Provider](user-provider.md) - Custom user identification
- 🔒 [Security Provider](security-provider.md) - Custom IP/context detection
- 🛡️ [Role Checker](role-checker.md) - Custom access control
- 📦 [Extra Data](extra-data.md) - Attach additional data to audit entries
- 🏷️ [Diff Label Resolvers](diff-label-resolvers.md) - Human-readable labels in audit diffs
- 🌳 [Histories](histories.md) - History of an object across entities, last change of a field, field labels, the `<twig:DhAuditor:History>` component
- 🔌 [Custom Provider](custom-provider.md) - Register a custom audit backend via tag
