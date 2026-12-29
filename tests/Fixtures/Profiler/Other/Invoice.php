<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Fixtures\Profiler\Other;

use DH\Auditor\Attribute\Auditable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Marked, but its entity manager is not one of the auditing services.
 */
#[Auditable]
#[ORM\Entity]
#[ORM\Table(name: 'invoice')]
class Invoice
{
    #[ORM\Id]
    #[ORM\Column]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    public ?int $id = null;

    public function __construct(#[ORM\Column]
        public string $reference) {}
}
