<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\App\EasyAdmin;

use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use DH\AuditorBundle\Helper\UrlHelper;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminDashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\Dashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\MenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Config\UserMenu;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractDashboardController;
use Symfony\Component\Security\Core\User\UserInterface;

#[AdminDashboard(routePath: '/admin', routeName: 'admin')]
final class DashboardController extends AbstractDashboardController
{
    #[\Override]
    public function configureDashboard(): Dashboard
    {
        return parent::configureDashboard()->setLocales(['en', 'fr']);
    }

    #[\Override]
    public function configureMenuItems(): iterable
    {
        // ends as the URL of the viewer does
        yield MenuItem::linkToUrl('Other application', null, 'https://intranet.example/apps/audit');

        yield MenuItem::subMenu('Tools')->setSubItems([
            MenuItem::linkToUrl('Audit log', 'fa fa-clock-rotate-left', $this->generateUrl('dh_auditor_list_audits')),
        ]);

        yield MenuItem::linkToUrl('Tag history', null, $this->generateUrl('dh_auditor_show_entity_stream', ['entity' => UrlHelper::namespaceToParam(Tag::class)]));
    }

    /**
     * No logout link: the firewall of the test application has no logout.
     */
    #[\Override]
    public function configureUserMenu(UserInterface $user): UserMenu
    {
        return parent::configureUserMenu($user)->setMenuItems([]);
    }
}
