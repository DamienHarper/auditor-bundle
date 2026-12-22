<?php

declare(strict_types=1);

namespace DH\AuditorBundle\EasyAdmin;

use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\AuditorBundle\Tests\EasyAdmin\EasyAdminTest;
use DH\AuditorBundle\Twig\ViewableEntityExtension;
use DH\AuditorBundle\Viewer\AuditViewerUrlGenerator;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Creates the EasyAdmin action that opens the history of an entity in the viewer:
 *
 *     $actions->add(Crud::PAGE_INDEX, $this->historyActionFactory->create());
 *
 * The action is only shown for an entity whose history the viewer can show, to the users who may view its audits.
 *
 * @see EasyAdminTest
 */
final readonly class HistoryActionFactory
{
    public const string NAME = 'dhAuditorHistory';

    public function __construct(
        private AuditViewerUrlGenerator $urlGenerator,
        private ViewableEntityExtension $viewableEntity,
        private DoctrineProvider $provider,
    ) {}

    public function create(false|string|TranslatableInterface|null $label = null, ?string $icon = 'fa fa-clock-rotate-left'): Action
    {
        return Action::new(self::NAME, $label ?? new TranslatableMessage('audit.component.title', [], 'auditor'), $icon)
            ->linkToUrl(fn (object $entity): string => (string) $this->urlGenerator->generateEntityUrl($entity))
            ->displayIf(fn (object $entity): bool => $this->provider->hasAuditTable($entity) && null !== $this->urlGenerator->generateEntityUrl($entity) && $this->viewableEntity->isViewable($entity))
        ;
    }
}
