<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\DependencyInjection\Compiler;

use DH\AuditorBundle\DependencyInjection\Compiler\AttributeAgentToolsCompilerPass;
use DH\AuditorBundle\Tests\Fixtures\Agent\RecordingToolbox;
use Matthias\SymfonyDependencyInjectionTest\PhpUnit\AbstractCompilerPassTestCase;
use PHPUnit\Framework\Attributes\Small;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * @internal
 */
#[Small]
final class AttributeAgentToolsCompilerPassTest extends AbstractCompilerPassTestCase
{
    public function testTheToolboxesOfTheAgentsAreDecorated(): void
    {
        $this->setDefinition('ai.toolbox.support_agent', new Definition(RecordingToolbox::class)->addTag('ai.toolbox', ['name' => 'support']));
        $this->setDefinition('ai.toolbox.billing', new Definition(RecordingToolbox::class)->addTag('ai.toolbox'));
        $this->setDefinition('app.toolbox', new Definition(RecordingToolbox::class));

        $this->compile();

        foreach (['ai.toolbox.support_agent' => 'support', 'ai.toolbox.billing' => 'billing'] as $id => $agent) {
            $this->assertContainerBuilderHasServiceDefinitionWithArgument('.dh_auditor.agent_toolbox.'.$id, 1, $agent);
            $this->assertContainerBuilderServiceDecoration('.dh_auditor.agent_toolbox.'.$id, $id);
        }

        $this->assertContainerBuilderNotHasService('.dh_auditor.agent_toolbox.app.toolbox');
    }

    protected function registerCompilerPass(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new AttributeAgentToolsCompilerPass());
    }
}
