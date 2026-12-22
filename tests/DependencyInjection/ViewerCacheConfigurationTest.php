<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\DependencyInjection;

use DH\AuditorBundle\DHAuditorBundle;
use DH\AuditorBundle\Viewer\ActivityGraphProvider;
use DH\AuditorBundle\Viewer\DatabaseIdentifier;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Nyholm\BundleTest\TestKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * @internal
 */
#[Small]
final class ViewerCacheConfigurationTest extends KernelTestCase
{
    /**
     * Arguments of the ActivityGraphProvider service, captured before private services are removed.
     *
     * @var list<mixed>
     */
    private static array $arguments = [];

    /**
     * @param array{enabled: bool, pool: ?string, ttl: int, graph: bool} $expected
     */
    #[DataProvider('provideTheCacheOfTheViewerCases')]
    public function testTheCacheOfTheViewer(mixed $viewer, array $expected): void
    {
        $this->bootWith($viewer);

        [, , $enabled, $ttl, $pool, $graph, $databaseIdentifier] = self::$arguments;
        $this->assertInstanceOf(Reference::class, $databaseIdentifier);
        $this->assertSame(DatabaseIdentifier::class, (string) $databaseIdentifier, 'Each database has its own cached values.');
        $this->assertSame($expected, [
            'enabled' => $enabled,
            'pool' => $pool instanceof Reference ? (string) $pool : $pool,
            'ttl' => $ttl,
            'graph' => $graph,
        ]);
    }

    /**
     * @return iterable<string, array{mixed, array{enabled: bool, pool: ?string, ttl: int, graph: bool}}>
     */
    public static function provideTheCacheOfTheViewerCases(): iterable
    {
        $defaults = ['enabled' => true, 'pool' => 'cache.app', 'ttl' => 300, 'graph' => true];
        $off = array_replace($defaults, ['enabled' => false, 'pool' => null]);

        yield 'viewer: true' => [true, $defaults];

        yield 'defaults' => [['enabled' => true], $defaults];

        yield 'null: the defaults' => [['enabled' => true, 'cache' => null], $defaults];

        yield 'on without the graph' => [['enabled' => true, 'activity_graph' => ['enabled' => false]], array_replace($defaults, ['graph' => false])];

        yield 'false' => [['enabled' => true, 'cache' => false], $off];

        yield 'true' => [['enabled' => true, 'cache' => true], $defaults];

        yield 'enabled: false' => [['enabled' => true, 'cache' => ['enabled' => false]], $off];

        yield 'pool and ttl' => [['enabled' => true, 'cache' => ['pool' => 'cache.system', 'ttl' => 0]], array_replace($defaults, ['pool' => 'cache.system', 'ttl' => 0])];

        yield 'the former place' => [['enabled' => true, 'activity_graph' => ['cache' => ['pool' => 'cache.system', 'ttl' => 60]]], array_replace($defaults, ['pool' => 'cache.system', 'ttl' => 60])];

        yield 'turned off at the former place' => [['enabled' => true, 'activity_graph' => ['enabled' => false, 'cache' => ['enabled' => false]]], array_replace($off, ['graph' => false])];

        yield 'false at the former place' => [['enabled' => true, 'activity_graph' => ['enabled' => false, 'cache' => false]], array_replace($off, ['graph' => false])];

        yield 'both places: "viewer.cache" first, key by key' => [
            ['enabled' => true, 'cache' => ['ttl' => 3_600], 'activity_graph' => ['cache' => ['pool' => 'cache.system', 'ttl' => 60]]],
            array_replace($defaults, ['pool' => 'cache.system', 'ttl' => 3_600]),
        ];
    }

    #[DataProvider('provideACacheOfTheViewerThatCannotBeReadIsRefusedCases')]
    public function testACacheOfTheViewerThatCannotBeReadIsRefused(mixed $cache, string $message): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains($message);

        $this->bootWith(['enabled' => true, 'cache' => $cache]);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function provideACacheOfTheViewerThatCannotBeReadIsRefusedCases(): iterable
    {
        yield 'neither an array nor a boolean' => ['cache.app', 'The "viewer.cache" option of the doctrine provider must be an array or a boolean, string given.'];

        yield 'unknown key' => [['store' => 'redis'], 'Unknown "viewer.cache" option of the doctrine provider: "store" ("enabled", "pool" and "ttl" are supported).'];

        yield 'enabled' => [['enabled' => 'yes'], 'The "viewer.cache.enabled" option of the doctrine provider must be a boolean, string given.'];

        yield 'pool' => [['pool' => 12], 'The "viewer.cache.pool" option of the doctrine provider must be the ID of a cache pool, int given.'];

        yield 'empty pool' => [['pool' => ''], 'The "viewer.cache.pool" option of the doctrine provider must be the ID of a cache pool, an empty string given.'];

        yield 'ttl' => [['ttl' => '1 hour'], 'The "viewer.cache.ttl" option of the doctrine provider must be a number of seconds (0 or more), string given.'];

        yield 'negative ttl' => [['ttl' => -1], 'The "viewer.cache.ttl" option of the doctrine provider must be a number of seconds (0 or more), -1 given.'];
    }

    #[\Override]
    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    /**
     * @param array<mixed> $options
     */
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

    private function bootWith(mixed $viewer): void
    {
        self::$arguments = [];
        $pass = new readonly class(static function (array $arguments): void {
            self::$arguments = $arguments;
        }) implements CompilerPassInterface {
            public function __construct(private \Closure $capture) {}

            public function process(ContainerBuilder $container): void
            {
                ($this->capture)(array_values($container->getDefinition(ActivityGraphProvider::class)->getArguments()));
            }
        };

        self::bootKernel(['config' => static function (TestKernel $kernel) use ($viewer, $pass): void {
            $kernel->setClearCacheAfterShutdown(true);
            $kernel->addTestBundle(DoctrineBundle::class);
            $kernel->addTestBundle(SecurityBundle::class);
            $kernel->addTestBundle(TwigBundle::class);
            foreach (['dh_auditor', 'doctrine', 'security'] as $config) {
                $kernel->addTestConfig(__DIR__.'/../Fixtures/Resources/config/'.$config.'.yaml');
            }

            $kernel->addTestConfig(static function (ContainerBuilder $container) use ($viewer): void {
                $container->loadFromExtension('dh_auditor', ['providers' => ['doctrine' => ['viewer' => $viewer]]]);
            });
            $kernel->addTestCompilerPass($pass, PassConfig::TYPE_BEFORE_OPTIMIZATION);
        }]);
    }
}
