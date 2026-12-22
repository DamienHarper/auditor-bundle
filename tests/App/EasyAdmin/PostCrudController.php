<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\App\EasyAdmin;

use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\AuditorBundle\EasyAdmin\HistoryActionFactory;
use DH\AuditorBundle\EasyAdmin\HistoryField;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

/**
 * @extends AbstractCrudController<Post>
 */
final class PostCrudController extends AbstractCrudController
{
    public function __construct(private readonly HistoryActionFactory $historyActionFactory) {}

    public static function getEntityFqcn(): string
    {
        return Post::class;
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
        yield TextField::new('title');

        yield HistoryField::new()->setLimit(1)->showDetails();
    }
}
