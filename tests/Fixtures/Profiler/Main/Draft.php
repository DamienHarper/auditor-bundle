<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Fixtures\Profiler\Main;

use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * Not audited, on the audited entity manager.
 */
#[ORM\Entity]
#[ORM\Table(name: 'draft')]
class Draft
{
    #[ORM\Id]
    #[ORM\Column]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    public ?int $id = null;

    /** @var Collection<int, Tag> */
    #[ORM\ManyToMany(targetEntity: Tag::class)]
    #[ORM\JoinTable(name: 'draft__tag')]
    public Collection $tags;

    public function __construct(#[ORM\Column]
        public string $title)
    {
        $this->tags = new ArrayCollection();
    }
}
