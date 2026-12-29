<?php

declare(strict_types=1);

namespace DH\AuditorBundle\DependencyInjection\Compiler;

use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectQueryEvent;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\AuditorBundle\Profiler\AuditorDataCollector;
use DH\AuditorBundle\Profiler\ChangeRecorder;
use DH\AuditorBundle\Profiler\TraceMiddleware;
use Doctrine\ORM\Events;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Registers the panel of the profiler, in debug mode only, when the application has a profiler.
 *
 * It must run before the passes that read the tags it uses: the listeners and the middlewares of DoctrineBundle, the
 * listeners and the data collectors of FrameworkBundle.
 */
final class RegisterProfilerCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('kernel.debug')
            || true !== $container->getParameter('kernel.debug')
            || !$container->has('profiler')
            || !$container->has('doctrine')
            || !$container->hasDefinition(DoctrineProvider::class)
        ) {
            return;
        }

        // closures: the event manager of a connection builds the recorder on the first flush
        $provider = new ServiceClosureArgument(new Reference(DoctrineProvider::class));
        $registry = new ServiceClosureArgument(new Reference('doctrine'));

        // every connection, the ones that are not audited too: their changes are told as such
        $container->register(ChangeRecorder::class, ChangeRecorder::class)
            ->setArguments([$provider, $registry])
            ->addTag('doctrine.event_listener', ['event' => Events::onFlush, 'priority' => ChangeRecorder::ON_FLUSH_PRIORITY])
            ->addTag('doctrine.event_listener', ['event' => Events::postFlush, 'priority' => ChangeRecorder::POST_FLUSH_PRIORITY])
            ->addTag('kernel.event_listener', ['event' => LifecycleEvent::class, 'method' => 'onLifecycleEvent', 'priority' => PHP_INT_MAX])
            ->addTag('kernel.event_listener', ['event' => DirectQueryEvent::class, 'method' => 'onDirectQuery'])
            ->addTag('kernel.reset', ['method' => 'reset'])
        ;

        // around the auditor middleware: the statements that write the audit entries at commit time are not direct writes
        $container->register(TraceMiddleware::class, TraceMiddleware::class)
            ->setArguments([new Reference(ChangeRecorder::class)])
            ->addTag('doctrine.middleware', ['priority' => -1_024])
        ;

        $container->register(AuditorDataCollector::class, AuditorDataCollector::class)
            ->setArguments([new Reference(ChangeRecorder::class), $provider, $registry])
            ->addTag('data_collector', ['id' => 'dh_auditor', 'template' => AuditorDataCollector::getTemplate()])
        ;
    }
}
