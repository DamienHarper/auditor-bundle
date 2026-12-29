<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\DependencyInjection\Compiler;

use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\AuditorBundle\DependencyInjection\Compiler\RegisterProfilerCompilerPass;
use DH\AuditorBundle\Profiler\AuditorDataCollector;
use DH\AuditorBundle\Profiler\ChangeRecorder;
use DH\AuditorBundle\Profiler\TraceMiddleware;
use Matthias\SymfonyDependencyInjectionTest\PhpUnit\AbstractCompilerPassTestCase;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @internal
 */
#[Small]
final class RegisterProfilerCompilerPassTest extends AbstractCompilerPassTestCase
{
    public function testPanelIsRegistered(): void
    {
        $this->setUpServices(true, ['profiler', 'doctrine', DoctrineProvider::class]);

        $this->compile();

        $this->assertContainerBuilderHasServiceDefinitionWithTag(ChangeRecorder::class, 'kernel.reset', ['method' => 'reset']);
        $this->assertContainerBuilderHasServiceDefinitionWithTag(AuditorDataCollector::class, 'data_collector', ['id' => 'dh_auditor', 'template' => '@DHAuditor/Collector/auditor.html.twig']);
        $this->assertContainerBuilderHasServiceDefinitionWithTag(TraceMiddleware::class, 'doctrine.middleware', ['priority' => -1_024]);
    }

    /**
     * @param list<string> $services
     */
    #[TestWith([false, ['profiler', 'doctrine', DoctrineProvider::class]], 'without debug')]
    #[TestWith([true, ['doctrine', DoctrineProvider::class]], 'without profiler')]
    #[TestWith([true, ['profiler', DoctrineProvider::class]], 'without DoctrineBundle')]
    #[TestWith([true, ['profiler', 'doctrine']], 'without the Doctrine provider')]
    public function testPanelIsNotRegistered(bool $isDebug, array $services): void
    {
        $this->setUpServices($isDebug, $services);

        $this->compile();

        foreach ([ChangeRecorder::class, AuditorDataCollector::class, TraceMiddleware::class] as $service) {
            $this->assertContainerBuilderNotHasService($service);
        }
    }

    protected function registerCompilerPass(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new RegisterProfilerCompilerPass());
    }

    /**
     * @param list<string> $services
     */
    private function setUpServices(bool $isDebug, array $services): void
    {
        $this->container->setParameter('kernel.debug', $isDebug);
        foreach ($services as $service) {
            $this->container->register($service, \stdClass::class)->setPublic(true);
        }
    }
}
