<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Test;

use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\SingleTable\Bike;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\SingleTable\Car;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\SingleTable\Vehicle;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\SchemaSetupTrait;
use DH\AuditorBundle\Test\AuditAssertionsTrait;
use DH\AuditorBundle\Tests\Fixtures\Assertions\Settings;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Small;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Runs in the "assertions" environment of the test application, which maps a single table hierarchy and an entity
 * with a JSON field.
 *
 * @internal
 */
#[Small]
final class AuditAssertionsInheritanceAndJsonTest extends KernelTestCase
{
    use AuditAssertionsTrait;
    use SchemaSetupTrait;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel(['environment' => 'assertions']);

        $this->createAndInitDoctrineProvider();
        $this->configureEntities();
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();
    }

    public function testOnlyTheEntriesOfTheClassOfASingleTableHierarchyAreRead(): void
    {
        $car = new Car()->setLabel('car')->setWheels(4);
        $bike = new Bike()->setLabel('bike')->setWheels(2);
        $this->entityManager()->persist($car);
        $this->entityManager()->persist($bike);
        $this->entityManager()->flush();

        $this->assertAuditCount(1, Car::class);
        $this->assertAuditCount(1, Bike::class);
        $this->assertAuditCount(0, Vehicle::class);
        $this->assertSame((string) $car->getId(), self::getAuditEntries(Car::class)[0]->objectId);
    }

    public function testAJsonDeepDiffFails(): void
    {
        $settings = new Settings('settings', ['theme' => 'dark']);
        $this->entityManager()->persist($settings);
        $this->entityManager()->flush();

        $settings->options = ['theme' => 'light'];
        $this->entityManager()->flush();

        $id = (int) $settings->getId();
        $this->assertTrue(self::getAuditEntries(Settings::class, $id, 'update')[0]->isDeepDiff('options'));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('is a JSON deep diff');

        $this->assertAuditFieldChanged(Settings::class, $id, 'options', ['theme' => 'dark'], ['theme' => 'light']);
    }

    public function testTheFieldsBesideAJsonDeepDiffAreAsserted(): void
    {
        $settings = new Settings('settings', ['theme' => 'dark']);
        $this->entityManager()->persist($settings);
        $this->entityManager()->flush();

        $settings->name = 'renamed';
        $settings->options = ['theme' => 'light'];
        $this->entityManager()->flush();

        $this->assertAuditFieldChanged(Settings::class, (int) $settings->getId(), 'name', 'settings', 'renamed');
    }

    private function createAndInitDoctrineProvider(): void
    {
        $provider = self::getContainer()->get(DoctrineProvider::class);
        $this->assertInstanceOf(DoctrineProvider::class, $provider);
        $this->provider = $provider;
    }

    private function configureEntities(): void
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);
        $configuration->setEntities([
            Vehicle::class => ['enabled' => true],
            Car::class => ['enabled' => true],
            Bike::class => ['enabled' => true],
            Settings::class => ['enabled' => true],
        ]);
    }

    private function entityManager(): EntityManagerInterface
    {
        return $this->provider->getAuditingServiceForEntity(Settings::class)->getEntityManager();
    }
}
