<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Fixtures\Profiler\Other;

use DH\Auditor\Attribute\Auditable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Marked as not audited.
 */
#[Auditable(enabled: false)]
#[ORM\Entity]
#[ORM\Table(name: 'refund')]
class Refund
{
    #[ORM\Id]
    #[ORM\Column]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    public ?int $id = null;

    public function __construct(#[ORM\Column]
        public string $reference) {}
}
