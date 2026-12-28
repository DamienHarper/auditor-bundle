<?php

declare(strict_types=1);

namespace DH\AuditorBundle\EasyAdmin;

use DH\AuditorBundle\Tests\EasyAdmin\EasyAdminTest;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Field\FieldInterface;
use EasyCorp\Bundle\EasyAdminBundle\EasyAdminBundle;
use EasyCorp\Bundle\EasyAdminBundle\Field\FieldTrait;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * The history of the entity, on the detail page of an EasyAdmin CRUD controller: the <twig:DhAuditor:History> component
 * as a field.
 *
 *     yield HistoryField::new();
 *
 * Needs EasyAdmin 5, which requires symfony/ux-twig-component. A user who may not view the audits of the entity sees an
 * empty history; setPermission() hides the field.
 *
 * @see EasyAdminTest
 */
final class HistoryField implements FieldInterface
{
    use FieldTrait;

    public const string NAME = 'dhAuditorHistory';

    public const string OPTION_LIMIT = 'limit';

    public const string OPTION_ATTACHED = 'attached';

    public const string OPTION_DETAILS = 'details';

    /**
     * Whether the actions are rendered with the Timeline component of EasyAdmin (when it has one, since 5.12), rather
     * than as the rows of the viewer.
     */
    public const string OPTION_TIMELINE = 'timeline';

    /**
     * @param string $propertyName name of the field, which reads no property of the entity
     */
    public static function new(string $propertyName = self::NAME, bool|string|TranslatableInterface|null $label = false): self
    {
        return new self()
            ->setProperty($propertyName)
            // the component has its own title
            ->setLabel($label)
            ->setVirtual(true)
            ->setTemplatePath('@DHAuditor/EasyAdmin/history_field.html.twig')
            ->addCssClass('field-dh-auditor-history')
            ->addCssFiles('bundles/dhauditor/app.css')
            ->setCustomOption(self::OPTION_LIMIT, null)
            ->setCustomOption(self::OPTION_ATTACHED, true)
            ->setCustomOption(self::OPTION_DETAILS, false)
            ->setCustomOption(self::OPTION_TIMELINE, version_compare(EasyAdminBundle::VERSION, '5.12', '>='))
            ->onlyOnDetail()
        ;
    }

    /**
     * Actions per page (the page size of the viewer by default).
     */
    public function setLimit(int $limit): self
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException(\sprintf('The argument of the "%s()" method must be a positive integer, %d given.', __METHOD__, $limit));
        }

        return $this->setCustomOption(self::OPTION_LIMIT, $limit);
    }

    /**
     * Whether the actions on the entities attached to this one (audit roots) are included.
     */
    public function showAttached(bool $attached = true): self
    {
        return $this->setCustomOption(self::OPTION_ATTACHED, $attached);
    }

    /**
     * Technical details of the actions: false, true, or the role that sees them.
     */
    public function showDetails(bool|string $details = true): self
    {
        return $this->setCustomOption(self::OPTION_DETAILS, $details);
    }
}
