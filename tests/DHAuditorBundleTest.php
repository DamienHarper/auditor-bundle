<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests;

use DH\Auditor\Auditor;
use DH\Auditor\Blame\BlameContextStack;
use DH\Auditor\Configuration;
use DH\Auditor\Configuration as AuditorConfiguration;
use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\EventSubscriber\AuditEventSubscriber;
use DH\Auditor\Provider\Doctrine\Configuration as DoctrineProviderConfiguration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Command\RevertCommand;
use DH\Auditor\Provider\Doctrine\Persistence\Command\SnapshotCommand;
use DH\Auditor\Provider\Doctrine\Persistence\Event\CreateSchemaListener;
use DH\Auditor\Provider\Doctrine\Persistence\Event\TableSchemaListener;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\AuditorBundle\Agent\AgentToolbox;
use DH\AuditorBundle\Controller\RevertController;
use DH\AuditorBundle\Controller\ViewerController;
use DH\AuditorBundle\DHAuditorBundle;
use DH\AuditorBundle\Event\ConsoleEventSubscriber;
use DH\AuditorBundle\Event\ViewerAccessListener;
use DH\AuditorBundle\Messenger\BlameContextMiddleware;
use DH\AuditorBundle\Tests\Fixtures\Agent\RecordingToolbox;
use DH\AuditorBundle\Tests\Fixtures\Provider\StubProviderA;
use DH\AuditorBundle\Tests\Fixtures\User\CustomUserProvider;
use DH\AuditorBundle\User\ConsoleUserProvider;
use DH\AuditorBundle\Viewer\ActionReverts;
use DH\AuditorBundle\Viewer\IntegrityStatuses;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Nyholm\BundleTest\TestKernel;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\Small;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\Toolbox\Event\ToolCallsRequested;
use Symfony\AI\Platform\EventListener\TemplateRendererListener;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\TemplateRenderer\StringTemplateRenderer;
use Symfony\AI\Platform\Message\TemplateRenderer\TemplateRendererRegistry;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * @internal
 */
#[Small]
final class DHAuditorBundleTest extends KernelTestCase
{
    public function testInitBundle(): void
    {
        // Boot the kernel with a config closure, the handleOptions call in createKernel is important for that to work
        self::bootKernel(['config' => static function (TestKernel $kernel): void {
            $kernel->setClearCacheAfterShutdown(false);

            // Add some other bundles we depend on
            $kernel->addTestBundle(DoctrineBundle::class);
            $kernel->addTestBundle(SecurityBundle::class);
            $kernel->addTestBundle(TwigBundle::class);

            // Add some configuration
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/dh_auditor.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/doctrine.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/security.yaml');
        }]);

        // Get the container
        $container = self::getContainer();

        $this->assertTrue($container->has(AuditorConfiguration::class));
        $this->assertInstanceOf(AuditorConfiguration::class, $container->get(AuditorConfiguration::class));

        $this->assertTrue($container->has(Auditor::class));
        $this->assertInstanceOf(Auditor::class, $container->get(Auditor::class));

        $this->assertTrue($container->has(DoctrineProviderConfiguration::class));
        $this->assertInstanceOf(DoctrineProviderConfiguration::class, $container->get(DoctrineProviderConfiguration::class));

        $this->assertTrue($container->has(DoctrineProvider::class));
        $this->assertInstanceOf(DoctrineProvider::class, $container->get(DoctrineProvider::class));

        $this->assertTrue($container->has('dh_auditor.provider.doctrine'));
        $this->assertInstanceOf(DoctrineProvider::class, $container->get('dh_auditor.provider.doctrine'));

        $this->assertTrue($container->has(Reader::class));
        $this->assertInstanceOf(Reader::class, $container->get(Reader::class));

        $this->assertTrue($container->has(TableSchemaListener::class));
        $this->assertInstanceOf(TableSchemaListener::class, $container->get(TableSchemaListener::class));

        $this->assertTrue($container->has(CreateSchemaListener::class));
        $this->assertInstanceOf(CreateSchemaListener::class, $container->get(CreateSchemaListener::class));

        $this->assertTrue($container->has(ViewerController::class));
        $this->assertInstanceOf(ViewerController::class, $container->get(ViewerController::class));

        $this->assertTrue($container->has(ConsoleEventSubscriber::class));
        $this->assertInstanceOf(ConsoleEventSubscriber::class, $container->get(ConsoleEventSubscriber::class));

        $kernel = self::$kernel;
        $this->assertInstanceOf(KernelInterface::class, $kernel);
        $command = new Application($kernel)->find('audit:snapshot');
        $this->assertInstanceOf(SnapshotCommand::class, $command instanceof LazyCommand ? $command->getCommand() : $command);
        $command = new Application($kernel)->find('audit:revert');
        $this->assertInstanceOf(RevertCommand::class, $command instanceof LazyCommand ? $command->getCommand() : $command);
    }

    public function testBlameContextServices(): void
    {
        self::bootKernel(['config' => static function (TestKernel $kernel): void {
            $kernel->addTestBundle(DoctrineBundle::class);
            $kernel->addTestBundle(SecurityBundle::class);
            $kernel->addTestBundle(TwigBundle::class);
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/dh_auditor.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/doctrine.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/security.yaml');

            // nothing uses these services in the test application: keep them in the container
            $kernel->addTestCompilerPass(new class implements CompilerPassInterface {
                public function process(ContainerBuilder $container): void
                {
                    $container->getDefinition(BlameContextStack::class)->setPublic(true);
                    $container->getDefinition(BlameContextMiddleware::class)->setPublic(true);
                    $container->getAlias('dh_auditor.blame_context_stack')->setPublic(true);
                    $container->getAlias('dh_auditor.messenger.blame_context_middleware')->setPublic(true);
                }
            });
        }]);

        $container = self::getContainer();
        $stack = $container->get(Configuration::class)->getBlameContextStack();

        $this->assertSame($stack, $container->get(BlameContextStack::class), 'The blame context stack service is the one of the auditor configuration.');
        $this->assertSame($stack, $container->get('dh_auditor.blame_context_stack'));
        $this->assertInstanceOf(BlameContextMiddleware::class, $container->get('dh_auditor.messenger.blame_context_middleware'));
    }

    /**
     * The toolbox of an agent, as the Symfony AI bundle declares it (the tag).
     */
    public function testTheToolsOfAnAgentRunInItsContext(): void
    {
        self::bootKernel(['config' => static function (TestKernel $kernel): void {
            $kernel->addTestBundle(DoctrineBundle::class);
            $kernel->addTestBundle(SecurityBundle::class);
            $kernel->addTestBundle(TwigBundle::class);
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/dh_auditor.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/doctrine.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/security.yaml');
            $kernel->addTestCompilerPass(new class implements CompilerPassInterface {
                public function process(ContainerBuilder $container): void
                {
                    $container->register('ai.toolbox.support', RecordingToolbox::class)
                        ->setArguments([new Reference(BlameContextStack::class)])
                        ->addTag('ai.toolbox', ['name' => 'support'])
                        ->setPublic(true)
                    ;
                    $container->setAlias('test.toolbox', '.dh_auditor.agent_toolbox.ai.toolbox.support.inner')->setPublic(true);
                }
            }, PassConfig::TYPE_BEFORE_OPTIMIZATION, 10);
        }]);

        $container = self::getContainer();
        $toolbox = $container->get('ai.toolbox.support');
        $this->assertInstanceOf(AgentToolbox::class, $toolbox);
        $dispatcher = $container->get('event_dispatcher');
        $this->assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        // the events of the platform (symfony/ai-agent 1.0.0-BETA1), with the listener that the Symfony AI bundle always adds
        $dispatcher->addSubscriber(new TemplateRendererListener(new TemplateRendererRegistry([new StringTemplateRenderer()])));
        $answers = [new ToolCallResult([new ToolCall('call_1', 'refund_order')]), new TextResult('Refunded.')];
        $platform = MockPlatformFactory::createPlatform(static function () use (&$answers): ResultInterface {
            return array_shift($answers) ?? new TextResult('');
        }, eventDispatcher: $dispatcher);
        $messages = new MessageBag(Message::ofUser('Refund my order.'));
        new Agent($platform, 'gpt', toolbox: $toolbox)->call($messages)->getResult();

        $inner = $container->get('test.toolbox');
        $this->assertInstanceOf(RecordingToolbox::class, $inner);
        $this->assertSame('support', $inner->contexts['call_1']?->label);
        $this->assertSame($messages->getId()->toRfc4122(), $inner->contexts['call_1']->data['run'] ?? null);

        // the event of the next versions
        $call = new ToolCall('call_2', 'refund_order');
        $dispatcher->dispatch(new ToolCallsRequested([$call], [], $messages));
        $toolbox->execute($call);
        $this->assertSame($messages->getId()->toRfc4122(), $inner->contexts['call_2']?->data['run'] ?? null);
    }

    public function testDoctrineProviderRegisteredWithAuditor(): void
    {
        self::bootKernel(['config' => static function (TestKernel $kernel): void {
            $kernel->setClearCacheAfterShutdown(false);
            $kernel->addTestBundle(DoctrineBundle::class);
            $kernel->addTestBundle(SecurityBundle::class);
            $kernel->addTestBundle(TwigBundle::class);
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/dh_auditor.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/doctrine.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/security.yaml');
        }]);

        $auditor = self::getContainer()->get(Auditor::class);
        Assert::assertInstanceOf(Auditor::class, $auditor);

        $this->assertTrue($auditor->hasProvider(DoctrineProvider::class), 'DoctrineProvider must be registered with Auditor via the compiler pass');
    }

    public function testAuditEventSubscriberIsDeclaredOnceInTheContainer(): void
    {
        self::bootKernel(['config' => static function (TestKernel $kernel): void {
            $kernel->setClearCacheAfterShutdown(false);
            $kernel->addTestBundle(DoctrineBundle::class);
            $kernel->addTestBundle(SecurityBundle::class);
            $kernel->addTestBundle(TwigBundle::class);
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/dh_auditor.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/doctrine.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/security.yaml');
        }]);

        $container = self::getContainer();

        // Instantiating the Auditor must not add the subscriber at runtime (deprecated on Symfony 8.2's
        // compiled dispatcher): the container declares it, so it is listed exactly once.
        $this->assertInstanceOf(Auditor::class, $container->get(Auditor::class));

        $dispatcher = $container->get('event_dispatcher');
        Assert::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        $listeners = $dispatcher->getListeners(LifecycleEvent::class);
        $subscribers = array_values(array_filter(
            $listeners,
            static fn (mixed $listener): bool => \is_array($listener) && $listener[0] instanceof AuditEventSubscriber,
        ));

        $this->assertCount(1, $subscribers, 'AuditEventSubscriber must be registered exactly once');
        $this->assertSame(AuditEventSubscriber::PRIORITY, $dispatcher->getListenerPriority(LifecycleEvent::class, $subscribers[0]));
    }

    public function testCustomProviderRegisteredViaTag(): void
    {
        self::bootKernel(['config' => static function (TestKernel $kernel): void {
            $kernel->setClearCacheAfterShutdown(false);
            $kernel->addTestBundle(DoctrineBundle::class);
            $kernel->addTestBundle(SecurityBundle::class);
            $kernel->addTestBundle(TwigBundle::class);
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/dh_auditor.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/doctrine.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/security.yaml');
            // Load the custom provider service definition (tagged dh_auditor.provider)
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/custom_provider.yaml');
        }]);

        $auditor = self::getContainer()->get(Auditor::class);
        Assert::assertInstanceOf(Auditor::class, $auditor);

        $this->assertTrue($auditor->hasProvider(StubProviderA::class), 'Custom provider tagged with dh_auditor.provider must be auto-registered with Auditor');
    }

    public function testConfiguredUserProviderIsRestoredAfterACommand(): void
    {
        self::bootKernel(['config' => static function (TestKernel $kernel): void {
            $kernel->setClearCacheAfterShutdown(false);
            $kernel->addTestBundle(DoctrineBundle::class);
            $kernel->addTestBundle(SecurityBundle::class);
            $kernel->addTestBundle(TwigBundle::class);
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/dh_auditor.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/doctrine.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/security.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/custom_user_provider.yaml');
        }]);

        $container = self::getContainer();
        $configuration = $container->get(AuditorConfiguration::class);
        Assert::assertInstanceOf(AuditorConfiguration::class, $configuration);
        $customUserProvider = $container->get('app.custom_user_provider');
        $this->assertInstanceOf(CustomUserProvider::class, $customUserProvider);
        $this->assertSame($customUserProvider, $configuration->getUserProvider(), 'The configured user provider is set on the auditor configuration.');

        $dispatcher = $container->get('event_dispatcher');
        Assert::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $command = new Command('app:test');
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $dispatcher->dispatch(new ConsoleCommandEvent($command, $input, $output), ConsoleEvents::COMMAND);
        $consoleUserProvider = $configuration->getUserProvider();
        $this->assertInstanceOf(ConsoleUserProvider::class, $consoleUserProvider, 'The console user provider is used while the command runs.');

        // a command run from another one
        $innerCommand = new Command('app:inner');
        $dispatcher->dispatch(new ConsoleCommandEvent($innerCommand, $input, $output), ConsoleEvents::COMMAND);
        $this->assertSame('app:inner', $consoleUserProvider()?->identifier);
        $dispatcher->dispatch(new ConsoleTerminateEvent($innerCommand, $input, $output, Command::SUCCESS), ConsoleEvents::TERMINATE);
        $this->assertSame($consoleUserProvider, $configuration->getUserProvider(), 'The outer command still runs: the console user provider stays.');
        $this->assertSame('app:test', $consoleUserProvider()?->identifier, 'The outer command is blamed again.');

        $dispatcher->dispatch(new ConsoleTerminateEvent($command, $input, $output, Command::SUCCESS), ConsoleEvents::TERMINATE);
        $this->assertSame($customUserProvider, $configuration->getUserProvider(), 'The configured user provider is restored once the command ends, not the default one.');
    }

    public function testBundleBootsWithNoProviders(): void
    {
        self::bootKernel(['config' => static function (TestKernel $kernel): void {
            $kernel->setClearCacheAfterShutdown(false);
            $kernel->addTestBundle(DoctrineBundle::class);
            $kernel->addTestBundle(SecurityBundle::class);
            $kernel->addTestBundle(TwigBundle::class);
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/no_providers.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/doctrine.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/security.yaml');
        }]);

        $container = self::getContainer();

        $this->assertTrue($container->has(Auditor::class), 'Auditor service must be registered even with no providers configured');
        $this->assertFalse($container->getParameter('dh_auditor.viewer_enabled'), 'dh_auditor.viewer_enabled must be false when no providers are configured');
    }

    public function testViewerEnabledParameterIsFalseByDefault(): void
    {
        self::bootKernel(['config' => static function (TestKernel $kernel): void {
            $kernel->setClearCacheAfterShutdown(false);
            $kernel->addTestBundle(DoctrineBundle::class);
            $kernel->addTestBundle(SecurityBundle::class);
            $kernel->addTestBundle(TwigBundle::class);
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/dh_auditor.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/doctrine.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/security.yaml');
        }]);

        $container = self::getContainer();

        $this->assertFalse($container->getParameter('dh_auditor.viewer_enabled'), 'dh_auditor.viewer_enabled must be false when viewer is not enabled in config');
    }

    public function testCompressionIsDisabledByDefault(): void
    {
        self::bootKernel(['config' => static function (TestKernel $kernel): void {
            $kernel->setClearCacheAfterShutdown(false);
            $kernel->addTestBundle(DoctrineBundle::class);
            $kernel->addTestBundle(SecurityBundle::class);
            $kernel->addTestBundle(TwigBundle::class);
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/dh_auditor.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/doctrine.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/security.yaml');
        }]);

        $configuration = self::getContainer()->get(DoctrineProviderConfiguration::class);
        Assert::assertInstanceOf(DoctrineProviderConfiguration::class, $configuration);

        $this->assertFalse($configuration->isCompressionEnabled(), '"compression" is disabled by default.');
    }

    public function testCompressionIsPassedToTheDoctrineProvider(): void
    {
        self::bootKernel(['config' => static function (TestKernel $kernel): void {
            $kernel->setClearCacheAfterShutdown(false);
            $kernel->addTestBundle(DoctrineBundle::class);
            $kernel->addTestBundle(SecurityBundle::class);
            $kernel->addTestBundle(TwigBundle::class);
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/dh_auditor.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/compression.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/doctrine.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/security.yaml');
        }]);

        $configuration = self::getContainer()->get(DoctrineProviderConfiguration::class);
        Assert::assertInstanceOf(DoctrineProviderConfiguration::class, $configuration);

        $this->assertTrue($configuration->isCompressionEnabled(), '"compression" is passed to the DoctrineProvider configuration.');
    }

    public function testMaskSecretIsPassedToTheDoctrineProvider(): void
    {
        self::bootKernel(['config' => static function (TestKernel $kernel): void {
            $kernel->setClearCacheAfterShutdown(false);
            $kernel->addTestBundle(DoctrineBundle::class);
            $kernel->addTestBundle(SecurityBundle::class);
            $kernel->addTestBundle(TwigBundle::class);
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/dh_auditor.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/mask_secret.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/doctrine.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/security.yaml');
        }]);

        $configuration = self::getContainer()->get(DoctrineProviderConfiguration::class);
        Assert::assertInstanceOf(DoctrineProviderConfiguration::class, $configuration);

        $this->assertSame('a-mask-secret-of-at-least-32-bytes', $configuration->getMaskSecret(), '"mask_secret" is passed to the DoctrineProvider configuration.');
    }

    public function testBatchSizeIsAutoByDefault(): void
    {
        self::bootKernel(['config' => static function (TestKernel $kernel): void {
            $kernel->setClearCacheAfterShutdown(false);
            $kernel->addTestBundle(DoctrineBundle::class);
            $kernel->addTestBundle(SecurityBundle::class);
            $kernel->addTestBundle(TwigBundle::class);
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/dh_auditor.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/doctrine.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/security.yaml');
        }]);

        $configuration = self::getContainer()->get(DoctrineProviderConfiguration::class);
        Assert::assertInstanceOf(DoctrineProviderConfiguration::class, $configuration);

        $this->assertTrue($configuration->isBatchSizeAuto());
    }

    public function testBatchSizeIsPassedToTheDoctrineProvider(): void
    {
        self::bootKernel(['config' => static function (TestKernel $kernel): void {
            $kernel->setClearCacheAfterShutdown(false);
            $kernel->addTestBundle(DoctrineBundle::class);
            $kernel->addTestBundle(SecurityBundle::class);
            $kernel->addTestBundle(TwigBundle::class);
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/dh_auditor.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/batch_size.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/doctrine.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/security.yaml');
        }]);

        $configuration = self::getContainer()->get(DoctrineProviderConfiguration::class);
        Assert::assertInstanceOf(DoctrineProviderConfiguration::class, $configuration);

        $this->assertFalse($configuration->isBatchSizeAuto(), '"batch_size" is passed to the DoctrineProvider configuration.');
        $this->assertSame(0, $configuration->getBatchSize());
    }

    public function testTheClientIpIsKeptByDefault(): void
    {
        $this->assertSame('192.168.1.42', $this->clientIpOfTheSecurityProvider([]));
    }

    public function testAnonymizeIpIsPassedToTheSecurityProvider(): void
    {
        $this->assertSame('192.168.1.0', $this->clientIpOfTheSecurityProvider([__DIR__.'/Fixtures/Resources/config/anonymize_ip.yaml']));
    }

    public function testAnonymizeIpAppliesToACustomSecurityProvider(): void
    {
        $this->assertSame('192.168.1.0', $this->clientIpOfTheSecurityProvider([
            __DIR__.'/Fixtures/Resources/config/custom_security_provider.yaml',
            __DIR__.'/Fixtures/Resources/config/anonymize_ip.yaml',
        ]));
    }

    public function testTheViewerAccessLogIsOffByDefault(): void
    {
        $this->assertSame([], $this->viewerAccessListenersOfAKernelBootedWith([__DIR__.'/Fixtures/Resources/config/viewer.yaml']));

        $configuration = self::getContainer()->getParameter('dh_auditor.provider.doctrine.configuration');
        $this->assertIsArray($configuration);
        $this->assertIsArray($configuration['viewer']);
        $this->assertFalse($configuration['viewer']['access_log'], '"access_log" is normalized to false.');
    }

    public function testTheViewerAccessLogListensToTheRequestAndTheResponse(): void
    {
        $this->assertSame(
            [KernelEvents::REQUEST => 'onRequest', KernelEvents::RESPONSE => 'onResponse'],
            $this->viewerAccessListenersOfAKernelBootedWith([__DIR__.'/Fixtures/Resources/config/access_log.yaml']),
        );
    }

    public function testTheViewerAccessLogMustBeABoolean(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains('The "viewer.access_log" option of the doctrine provider must be a boolean, string given.');

        $this->viewerAccessListenersOfAKernelBootedWith([__DIR__.'/Fixtures/Resources/config/access_log_not_boolean.yaml']);
    }

    public function testTheViewerAccessLogNeedsTheViewer(): void
    {
        $this->assertSame([], $this->viewerAccessListenersOfAKernelBootedWith([__DIR__.'/Fixtures/Resources/config/access_log_without_viewer.yaml']));
    }

    public function testTheViewerShowsTheIntegrityByDefault(): void
    {
        $this->viewerAccessListenersOfAKernelBootedWith([__DIR__.'/Fixtures/Resources/config/viewer.yaml']);

        $this->assertTrue(self::getContainer()->has(IntegrityStatuses::class));
        $configuration = self::getContainer()->getParameter('dh_auditor.provider.doctrine.configuration');
        $this->assertIsArray($configuration);
        $this->assertIsArray($configuration['viewer']);
        $this->assertTrue($configuration['viewer']['integrity'], '"integrity" is normalized to true.');
    }

    public function testTheIntegrityOfTheViewerCanBeTurnedOff(): void
    {
        $this->viewerAccessListenersOfAKernelBootedWith([__DIR__.'/Fixtures/Resources/config/viewer_integrity_off.yaml']);

        $this->assertFalse(self::getContainer()->has(IntegrityStatuses::class));
    }

    public function testTheEasyAdminDashboardOfTheViewerIsNullByDefault(): void
    {
        $this->viewerAccessListenersOfAKernelBootedWith([__DIR__.'/Fixtures/Resources/config/viewer.yaml']);

        $configuration = self::getContainer()->getParameter('dh_auditor.provider.doctrine.configuration');
        $this->assertIsArray($configuration);
        $this->assertIsArray($configuration['viewer']);
        $this->assertNull($configuration['viewer']['easyadmin_dashboard']);
    }

    public function testTheEasyAdminDashboardOfTheViewerMustBeADashboardController(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains('The "viewer.easyadmin_dashboard" option of the doctrine provider must be the class of an EasyAdmin dashboard controller, "DH\AuditorBundle\Controller\ViewerController" given.');

        $this->viewerAccessListenersOfAKernelBootedWith([__DIR__.'/Fixtures/Resources/config/viewer_easyadmin_not_a_dashboard.yaml']);
    }

    public function testTheRevertsOfTheViewerAreOffByDefault(): void
    {
        $this->viewerAccessListenersOfAKernelBootedWith([__DIR__.'/Fixtures/Resources/config/viewer.yaml']);

        $this->assertFalse(self::getContainer()->has(ActionReverts::class));
        $this->assertFalse(self::getContainer()->has(RevertController::class));
    }

    public function testTheRoleOfTheRevertsMustBeAString(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains('The "viewer.revert_role" option of the doctrine provider must be a role or null, bool given.');

        $this->viewerAccessListenersOfAKernelBootedWith([__DIR__.'/Fixtures/Resources/config/viewer_revert_role_not_string.yaml']);
    }

    public function testTheIntegrityOfTheViewerNeedsTheViewer(): void
    {
        $this->viewerAccessListenersOfAKernelBootedWith([]);

        $this->assertFalse(self::getContainer()->has(IntegrityStatuses::class));
    }

    public function testTheIntegrityOfTheViewerMustBeABoolean(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains('The "viewer.integrity" option of the doctrine provider must be a boolean, string given.');

        $this->viewerAccessListenersOfAKernelBootedWith([__DIR__.'/Fixtures/Resources/config/viewer_integrity_not_boolean.yaml']);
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

    /**
     * Client IP that the security provider set on the auditor configuration of a kernel booted with $configs gives for
     * a request from 192.168.1.42.
     *
     * @param list<string> $configs
     */
    private function clientIpOfTheSecurityProvider(array $configs): ?string
    {
        self::bootKernel(['config' => static function (TestKernel $kernel) use ($configs): void {
            $kernel->setClearCacheAfterShutdown(false);
            $kernel->addTestBundle(DoctrineBundle::class);
            $kernel->addTestBundle(SecurityBundle::class);
            $kernel->addTestBundle(TwigBundle::class);
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/dh_auditor.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/doctrine.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/security.yaml');
            foreach ($configs as $config) {
                $kernel->addTestConfig($config);
            }
        }]);

        $requestStack = self::getContainer()->get('request_stack');
        Assert::assertInstanceOf(RequestStack::class, $requestStack);
        $requestStack->push(Request::create('/', server: ['REMOTE_ADDR' => '192.168.1.42']));

        $configuration = self::getContainer()->get(AuditorConfiguration::class);
        Assert::assertInstanceOf(AuditorConfiguration::class, $configuration);
        $securityProvider = $configuration->getSecurityProvider();
        Assert::assertIsCallable($securityProvider);
        $security = $securityProvider();
        Assert::assertIsArray($security);

        return $security[0];
    }

    /**
     * Methods of ViewerAccessListener that listen to the kernel events, by event, in a kernel booted with $configs.
     *
     * @param list<string> $configs
     *
     * @return array<string, string>
     */
    private function viewerAccessListenersOfAKernelBootedWith(array $configs): array
    {
        self::bootKernel(['config' => static function (TestKernel $kernel) use ($configs): void {
            $kernel->setClearCacheAfterShutdown(false);
            $kernel->addTestBundle(DoctrineBundle::class);
            $kernel->addTestBundle(SecurityBundle::class);
            $kernel->addTestBundle(TwigBundle::class);
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/dh_auditor.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/doctrine.yaml');
            $kernel->addTestConfig(__DIR__.'/Fixtures/Resources/config/security.yaml');
            foreach ($configs as $config) {
                $kernel->addTestConfig($config);
            }
        }]);

        $dispatcher = self::getContainer()->get('event_dispatcher');
        $this->assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        $methods = [];
        foreach ([KernelEvents::REQUEST, KernelEvents::RESPONSE] as $event) {
            foreach ($dispatcher->getListeners($event) as $listener) {
                if (\is_array($listener) && $listener[0] instanceof ViewerAccessListener) {
                    \assert(\is_string($listener[1]));
                    $methods[$event] = $listener[1];
                }
            }
        }

        return $methods;
    }
}
