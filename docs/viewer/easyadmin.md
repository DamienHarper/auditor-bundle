---
description: "Show audit logs in an EasyAdmin 5 backend: the auditor-bundle viewer in the dashboard, a history field on the detail page of the CRUD controllers and a history action."
---

# EasyAdmin

> **The audit log in your EasyAdmin backend**

With [EasyAdmin](https://symfony.com/bundles/EasyAdminBundle/current/index.html) 5, the bundle shows its viewer inside
your dashboard, and gives your CRUD controllers a history field and a history action. There is nothing more to install:
these classes are available as soon as `easycorp/easyadmin-bundle` is. The history field needs
`symfony/ux-twig-component` 3.8 or later, which EasyAdmin already requires in an older version or this one.

## 🖥️ The Viewer in the Dashboard

Enable the viewer and name the dashboard controller that shows it:

```yaml
# config/packages/dh_auditor.yaml
dh_auditor:
    providers:
        doctrine:
            viewer:
                enabled: true
                easyadmin_dashboard: App\Controller\Admin\DashboardController
```

Every page of the [viewer](index.md) is then rendered in the layout of that dashboard, with its menu, its user menu and
its color scheme. Import the viewer routes under the path of the dashboard, so that the access rules of your backend
apply to them:

```yaml
# config/routes/dh_auditor.yaml
dh_auditor:
    resource: "@DHAuditorBundle/Controller/"
    type: auditor
    prefix: /admin      # the viewer answers at /admin/audit
```

Then add the viewer to the menu:

```php
// src/Controller/Admin/DashboardController.php
use EasyCorp\Bundle\EasyAdminBundle\Config\MenuItem;

public function configureMenuItems(): iterable
{
    // ...
    yield MenuItem::linkToUrl('Audit log', 'fa fa-clock-rotate-left', $this->generateUrl('dh_auditor_list_audits'));
}
```

> [!IMPORTANT]
> The dashboard only lends its layout: a `#[IsGranted]` attribute on its class does not protect the viewer. Secure the
> path with `access_control`, and the entities with `roles.view` (see [Access Control](index.md#-access-control)).

The item is selected on every page of the viewer. When the dashboard has [several
locales](https://symfony.com/bundles/EasyAdminBundle/current/dashboards.html), import the routes under its whole path,
locale included (`prefix: /admin/{_locale}`): the language menu then shows the same page in the other language.

An application with several dashboards shows the viewer in one of them.

If you already override `layout.html.twig` of the bundle, remove your override: it takes precedence over the option. To
change the layout of the viewer in the dashboard, override `EasyAdmin/layout.html.twig` under
`templates/bundles/DHAuditorBundle/`.

## 🕘 The History on the Detail Page

`HistoryField` shows the history of the entity, and of the entities attached to it, on the detail page of a CRUD
controller. It is the [`<twig:DhAuditor:History>` component](../customization/histories.md#-in-the-pages-of-your-application) as a field:

```php
use DH\AuditorBundle\EasyAdmin\HistoryField;

public function configureFields(string $pageName): iterable
{
    yield TextField::new('title');
    // ...
    yield HistoryField::new();
}
```

| Method           | Default                             | Description                                                         |
|------------------|-------------------------------------|---------------------------------------------------------------------|
| `setLimit()`     | the page size of the viewer         | Actions per page                                                    |
| `showAttached()` | `true`                              | Include the actions on the attached entities (audit roots)          |
| `showDetails()`  | `false`                             | Technical details of the actions: `true`, or the role that sees them |

The field only shows on the detail page, which you enable with
`$actions->add(Crud::PAGE_INDEX, Action::DETAIL)`. A user who may not view the audits of the entity (`roles.view`) sees
an empty history; hide the field altogether with `setPermission()`. It does not need the viewer: when it is disabled,
the history has no link to it.

### Timeline

With EasyAdmin 5.12 or later, the actions are items of its
[Timeline component](https://symfony.com/bundles/EasyAdminBundle/current/components.html#timeline), so that the history
looks like the rest of your backend:

| Timeline item | Action                                                                                                     |
|---------------|------------------------------------------------------------------------------------------------------------|
| Title         | The author and the phrase of the action                                                                    |
| Time          | The date of the action                                                                                     |
| Marker        | The kind of change: green for a creation, red for a deletion, gray for a snapshot, blue for the others     |
| Content       | Badges (origin, context, impersonator, *Sealed*), then the technical details, or the link to the action    |

Older versions of EasyAdmin show the rows of the viewer. To keep these rows with a recent version:

```php
yield HistoryField::new()->setCustomOption(HistoryField::OPTION_TIMELINE, false);
```

The *Sealed* badge marks the actions covered by the last seal of their audit tables, when
[integrity](../maintenance/integrity.md) is on and the viewer shows it (see [Integrity](index.md#-integrity)).

To change the timeline, override `EasyAdmin/_timeline.html.twig` under `templates/bundles/DHAuditorBundle/`
(`History/_row.html.twig` only applies without it).

## 🔗 The History Action

`HistoryActionFactory` creates the action that opens the history of an entity in the viewer:

```php
use DH\AuditorBundle\EasyAdmin\HistoryActionFactory;

final class PostCrudController extends AbstractCrudController
{
    public function __construct(private readonly HistoryActionFactory $historyActionFactory) {}

    public function configureActions(Actions $actions): Actions
    {
        return $actions
            ->add(Crud::PAGE_INDEX, $this->historyActionFactory->create())
            ->add(Crud::PAGE_EDIT, $this->historyActionFactory->create('Who changed this?', 'fa fa-user-clock'))
        ;
    }
}
```

The action is hidden when the viewer cannot show the history (viewer or auditor disabled, entity not audited or without audit table), and from
the users who may not view the audits of the entity.

## 🌙 Dark Mode

The viewer and the field follow the color scheme of EasyAdmin. The design tokens of the [theme](index.md#-theme) take
their dark values under its `ea-dark-scheme` class:

```css
:root { --dh-link: #4f46e5; }
.ea-dark-scheme { --dh-link: #a5b4fc; }
```

In the dashboard, the background of the viewer is the one of EasyAdmin (`--body-bg`). Change it on the element that sets
it:

```css
[data-dh-auditor-easyadmin] { --dh-background: #f8fafc; }
```
