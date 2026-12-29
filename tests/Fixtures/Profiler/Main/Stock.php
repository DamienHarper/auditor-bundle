<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Fixtures\Profiler\Main;

use DH\Auditor\Attribute\Auditable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Audited, with a field that is not typed: a number may be written as a string.
 */
#[Auditable]
#[ORM\Entity]
#[ORM\Table(name: 'stock')]
class Stock
{
    #[ORM\Id]
    #[ORM\Column]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    public ?int $id = null;

    public function __construct(#[ORM\Column(type: Types::INTEGER)]
        public mixed $quantity) {}
}
