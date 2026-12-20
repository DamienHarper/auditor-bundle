<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\DependencyInjection;

use DH\Auditor\Configuration;
use DH\Auditor\Mcp\Options;
use DH\Auditor\Mcp\Tool\AuditTools;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\AuditorBundle\Command\McpServerCommand;
use DH\AuditorBundle\Controller\McpController;
use DH\AuditorBundle\DHAuditorBundle;
use DH\AuditorBundle\Mcp\PhraserHistoryDescriber;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Nyholm\BundleTest\TestKernel;
use PHPUnit\Framework\Attributes\Small;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * @internal
 */
#[Small]
final class McpConfigurationTest extends KernelTestCase
{
    public function testDisabledByDefault(): void
    {
        $this->bootWithMcpConfig(null);
        $container = self::getContainer();

        $this->assertFalse($container->has(AuditTools::class));
        $this->assertFalse($container->has(McpServerCommand::class));
        $this->assertFalse($container->has(McpController::class));
        $this->assertFalse($container->getParameter('dh_auditor.mcp.http_enabled'));
    }

    public function testEnabled(): void
    {
        $this->bootWithMcpConfig('enabled');
        $container = self::getContainer();

        $options = $container->get('dh_auditor.mcp.options');
        $this->assertInstanceOf(Options::class, $options);
        $this->assertSame(10, $options->defaultLimit);
        $this->assertSame(50, $options->maxLimit);
        $this->assertSame(500, $options->maxDiffEntries);
        $this->assertTrue($options->exposeIp);
        $this->assertFalse($options->exposeUsername);
        $this->assertFalse($options->exposeExtraData);
        $this->assertSame(['email', Post::class.'::body'], $options->redactedFields);
        $this->assertFalse($options->valueSearch);
        $this->assertFalse($options->integrityStatus);

        $this->assertInstanceOf(AuditTools::class, $container->get(AuditTools::class));
        $this->assertInstanceOf(PhraserHistoryDescriber::class, $container->get(PhraserHistoryDescriber::class));
        $this->assertInstanceOf(McpServerCommand::class, $container->get(McpServerCommand::class));
        $this->assertFalse($container->has(McpController::class), 'The HTTP endpoint is off unless enabled.');
        $this->assertFalse($container->getParameter('dh_auditor.mcp.http_enabled'));

        // the core configuration does not receive the MCP options
        $this->assertInstanceOf(Configuration::class, $container->get(Configuration::class));
    }

    public function testHttp(): void
    {
        $this->bootWithMcpConfig('http');
        $container = self::getContainer();

        $this->assertTrue($container->getParameter('dh_auditor.mcp.http_enabled'));
        $this->assertInstanceOf(McpController::class, $container->get(McpController::class));
    }

    public function testInvalidLimit(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains('default_limit');

        $this->bootWithMcpConfig('invalid_limit');
    }

    #[\Override]
    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    #[\Override]
    protected static function createKernel(array $options = []): KernelInterface
    {
        /**
         * @var TestKernel $kernel
         */
        $kernel = parent::createKernel($options);
        $kernel->addTestBundle(DHAuditorBundle::class);
        $kernel->handleOptions($options);

        return $kernel;
    }

    private function bootWithMcpConfig(?string $name): void
    {
        self::bootKernel(['config' => static function (TestKernel $kernel) use ($name): void {
            $kernel->setClearCacheAfterShutdown(false);
            $kernel->addTestBundle(DoctrineBundle::class);
            $kernel->addTestBundle(SecurityBundle::class);
            $kernel->addTestBundle(TwigBundle::class);
            $kernel->addTestConfig(__DIR__.'/../Fixtures/Resources/config/dh_auditor.yaml');
            if (null !== $name) {
                $kernel->addTestConfig(__DIR__.'/../Fixtures/Resources/config/mcp/'.$name.'.yaml');
            }

            $kernel->addTestConfig(__DIR__.'/../Fixtures/Resources/config/doctrine.yaml');
            $kernel->addTestConfig(__DIR__.'/../Fixtures/Resources/config/security.yaml');
        }]);
    }
}
