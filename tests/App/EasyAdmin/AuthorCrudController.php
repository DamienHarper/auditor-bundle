<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\App\EasyAdmin;

use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\AuditorBundle\EasyAdmin\HistoryActionFactory;
use DH\AuditorBundle\EasyAdmin\HistoryField;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

/**
 * @extends AbstractCrudController<Author>
 */
final class AuthorCrudController extends AbstractCrudController
{
    public function __construct(private readonly HistoryActionFactory $historyActionFactory) {}

    public static function getEntityFqcn(): string
    {
        return Author::class;
    }

    #[\Override]
    public function configureActions(Actions $actions): Actions
    {
        return $actions
            ->add(Crud::PAGE_INDEX, $this->historyActionFactory->create())
        ;
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('fullname');

        yield HistoryField::new();
    }
}
