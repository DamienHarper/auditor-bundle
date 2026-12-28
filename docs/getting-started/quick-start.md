---
description: "Audit a Doctrine entity in a Symfony application in five minutes: install the bundle, mark the entity, create the audit table, then read its history in the viewer or in code."
---

# Quick Start

This page takes a Symfony application with Doctrine ORM from nothing to its first audit entry. It assumes an
`App\Entity\Post` entity; adapt the names to yours.

## 📦 1. Install the bundle

```bash
composer require damienharper/auditor-bundle
```

Symfony Flex registers the bundle and adds the routes of the viewer (`config/routes/dh_auditor.yaml`). Without Flex,
see [Installation](installation.md).

## 🏷️ 2. Mark the entity as auditable

```php
<?php

namespace App\Entity;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\Ignore;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[Auditable]
class Post
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private string $title = '';

    #[ORM\Column(type: 'text')]
    private string $body = '';

    #[ORM\Column(nullable: true)]
    #[Ignore]                     // never recorded
    private ?\DateTimeImmutable $viewedAt = null;

    // getters and setters…
}
```

The YAML configuration can list the entities instead, or in addition (see [Attributes](../configuration/attributes.md)).

## 👁️ 3. Turn the viewer on

```yaml
# config/packages/dh_auditor.yaml
dh_auditor:
    providers:
        doctrine:
            viewer: true
```

Protect it before going further: without roles, every visitor can read it.

```yaml
# config/packages/security.yaml
security:
    access_control:
        - { path: ^/audit, roles: ROLE_ADMIN }
```

## 🗄️ 4. Create the audit table

```bash
bin/console audit:schema:update --dump-sql   # review
bin/console audit:schema:update --force
```

With Doctrine Migrations, `doctrine:migrations:diff` includes the audit tables in the next migration instead.

## ✍️ 5. Make a change

Any flush of an audited entity writes its audit entries, in the same database transaction:

```php
$post = new Post();
$post->setTitle('Hello auditor');
$entityManager->persist($post);
$entityManager->flush();          // one "insert" entry in post_audit

$post->setTitle('Hello again');
$entityManager->flush();          // one "update" entry: title, old and new value
```

The entries record the logged-in user and the client IP; a console command is recorded under its name.

No entry? The [Auditor panel of the profiler](../troubleshooting.md) tells why, and so does `bin/console audit:doctor`.

## 🔍 6. Read the history

Open `/audit`: the overview lists the audited entities, each action links to its details and to the history of the
object.

In code, the `Reader` service is autowirable:

```php
use App\Entity\Post;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;

final class PostHistory
{
    public function __construct(private readonly Reader $reader) {}

    /** @return array<\DH\Auditor\Model\Entry> */
    public function of(Post $post): array
    {
        return $this->reader->createQuery(Post::class, ['object_id' => $post->getId()])->execute();
    }
}
```

Each `Entry` gives the operation (`$entry->type`), the changes (`$entry->getDiffs()`), the user
(`$entry->username`) and the date (`$entry->createdAt`): see
[Audit entries](https://damienharper.github.io/auditor-docs/auditor/concepts/entries).

## 🚀 Next Steps

- [Configuration](../configuration/index.md): every `dh_auditor` option
- [Histories](../customization/histories.md): the history of an object and of what belongs to it, in your pages
- [Viewer](../viewer/index.md): pages, access control, export, theme
- [Retention](../maintenance/retention.md): keep the audit tables small
- [Testing](../testing.md): assert what your code recorded
