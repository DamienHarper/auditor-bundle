<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Fixtures\Profiler\Other;

use Doctrine\ORM\Mapping as ORM;

/**
 * Not marked, on an entity manager that is not one of the auditing services.
 */
#[ORM\Entity]
#[ORM\Table(name: 'parcel')]
class Parcel
{
    #[ORM\Id]
    #[ORM\Column]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    public ?int $id = null;

    public function __construct(#[ORM\Column]
        public string $reference) {}
}
