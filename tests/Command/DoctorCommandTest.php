<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Command;

use DH\AuditorBundle\DHAuditorBundle;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Nyholm\BundleTest\TestKernel;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * @internal
 */
#[Small]
final class DoctorCommandTest extends KernelTestCase
{
    /**
     * The command is there without the Doctrine provider, which is one of the reasons why nothing is audited.
     */
    #[TestWith(['no_providers.yaml', 'The Doctrine provider is not registered: no entity is audited.'])]
    #[TestWith(['dh_auditor.yaml', 'Entity manager "doctrine.orm.default_entity_manager"'])]
    public function testCommand(string $config, string $expected): void
    {
        $kernel = self::bootKernel(['config' => static function (TestKernel $kernel) use ($config): void {
            $kernel->setClearCacheAfterShutdown(true);
            $kernel->addTestBundle(DoctrineBundle::class);
            $kernel->addTestBundle(SecurityBundle::class);
            $kernel->addTestBundle(TwigBundle::class);
            foreach ([$config, 'doctrine.yaml', 'security.yaml'] as $file) {
                $kernel->addTestConfig(__DIR__.'/../Fixtures/Resources/config/'.$file);
            }
        }]);

        $tester = new CommandTester(new Application($kernel)->find('audit:doctor'));

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString($expected, $tester->getDisplay());
    }

    #[\Override]
    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    #[\Override]
    protected static function createKernel(array $options = []): KernelInterface
    {
        $kernel = parent::createKernel($options);
        Assert::assertInstanceOf(TestKernel::class, $kernel);
        $kernel->addTestBundle(DHAuditorBundle::class);
        $kernel->handleOptions($options);

        return $kernel;
    }
}
