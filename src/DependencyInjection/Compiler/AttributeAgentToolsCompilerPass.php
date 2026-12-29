<?php

declare(strict_types=1);

namespace DH\AuditorBundle\DependencyInjection\Compiler;

use DH\Auditor\Blame\BlameContextStack;
use DH\AuditorBundle\Agent\AgentRunTracker;
use DH\AuditorBundle\Agent\AgentToolbox;
use DH\AuditorBundle\Tests\DependencyInjection\Compiler\AttributeAgentToolsCompilerPassTest;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Attributes the changes made by the tools of the AI agents: decorates each service tagged "ai.toolbox" (the toolboxes
 * of the agents of the Symfony AI bundle, or of the application) with AgentToolbox. The "name" attribute of the tag is
 * the name of the agent, the end of the service id ("ai.toolbox.<name>") without it.
 *
 * @see AttributeAgentToolsCompilerPassTest
 */
final class AttributeAgentToolsCompilerPass implements CompilerPassInterface
{
    public const string TAG = 'ai.toolbox';

    public function process(ContainerBuilder $container): void
    {
        /** @var array<string, list<array<string, mixed>>> $toolboxes */
        $toolboxes = $container->findTaggedServiceIds(self::TAG);
        foreach ($toolboxes as $id => $tags) {
            $name = $tags[0]['name'] ?? null;

            $container->setDefinition('.dh_auditor.agent_toolbox.'.$id, new Definition(AgentToolbox::class, [
                new Reference('.inner'),
                \is_string($name) && '' !== $name ? $name : (string) preg_replace('/^ai\.toolbox\./', '', $id),
                new Reference(BlameContextStack::class),
                new Reference(AgentRunTracker::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ])->setDecoratedService($id));
        }
    }
}
