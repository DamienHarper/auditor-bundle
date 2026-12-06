<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Fixtures\Assertions;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Entity with a JSON field, whose changes are recorded as deep diffs.
 */
#[ORM\Entity]
#[ORM\Table(name: 'assertions_settings')]
class Settings
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(
        #[ORM\Column(type: Types::STRING, length: 50)]
        public string $name,
        #[ORM\Column(type: Types::JSON)]
        public array $options = [],
    ) {}

    public function getId(): ?int
    {
        return $this->id;
    }
}
