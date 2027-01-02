<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Docs;

use DH\Auditor\Provider\Doctrine\Configuration as DoctrineConfiguration;
use DH\AuditorBundle\DHAuditorBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ConfigurationExtensionInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The configuration page documents every option at its level: the root options of the bundle in "Global Options"
 * and at the root of the quick reference, the options of the doctrine provider (those of its Configuration, plus
 * those the bundle keeps for itself, such as "retention", but those it nests in "integrity") in "Doctrine Provider
 * Options" and under "providers.doctrine".
 *
 * @internal
 */
#[Small]
final class ConfigurationPageTest extends TestCase
{
    private const string PAGE = __DIR__.'/../../docs/configuration/index.md';

    #[DataProvider('provideEveryOptionHasASectionCases')]
    public function testEveryOptionHasASection(string $level, string $section): void
    {
        if (1 !== preg_match('/^## \S+ '.$section.'\n(.*?)(?=^## )/ms', $this->page(), $match)) {
            $this->fail(\sprintf('No "%s" section in docs/configuration/index.md.', $section));
        }

        preg_match_all('/^### (.+)$/m', $match[1], $headings);
        $documented = array_merge(...\array_map(static fn (string $heading): array => preg_split('/\s*[,\/]\s*/', $heading) ?: [], $headings[1]));

        $this->assertSame([], array_values(array_diff($this->options($level), $documented)), \sprintf('Options without a "###" section under "%s" in docs/configuration/index.md.', $section));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideEveryOptionHasASectionCases(): iterable
    {
        yield 'root' => ['root', 'Global Options'];

        yield 'doctrine' => ['doctrine', 'Doctrine Provider Options'];
    }

    #[DataProvider('provideEveryOptionIsInTheQuickReferenceCases')]
    public function testEveryOptionIsInTheQuickReference(string $level, int $indent): void
    {
        if (1 !== preg_match('/^## \S+ Quick Reference\n\n```yaml\n(.+?)```/ms', $this->page(), $match)) {
            $this->fail('No quick reference in docs/configuration/index.md.');
        }

        preg_match_all('/^ {'.$indent.'}(\w+):/m', $match[1], $keys);

        $this->assertSame([], array_values(array_diff($this->options($level), $keys[1])), 'Options missing from the quick reference of docs/configuration/index.md, or not at their level.');
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideEveryOptionIsInTheQuickReferenceCases(): iterable
    {
        yield 'root' => ['root', 4];

        yield 'doctrine' => ['doctrine', 12];
    }

    /**
     * @return list<string>
     */
    private function options(string $level): array
    {
        $bundle = new DHAuditorBundle();

        if ('root' === $level) {
            $extension = $bundle->getContainerExtension();
            $this->assertInstanceOf(ConfigurationExtensionInterface::class, $extension);
            $configuration = $extension->getConfiguration([], new ContainerBuilder());
            $this->assertInstanceOf(ConfigurationInterface::class, $configuration);
            $root = $configuration->getConfigTreeBuilder()->buildTree();
            $this->assertInstanceOf(ArrayNode::class, $root);

            // "providers" is the group of the doctrine options
            return array_values(array_diff(array_keys($root->getChildren()), ['providers']));
        }

        $resolver = new OptionsResolver();

        try {
            new \ReflectionMethod(DoctrineConfiguration::class, 'configureOptions')
                ->invoke(new \ReflectionClass(DoctrineConfiguration::class)->newInstanceWithoutConstructor(), $resolver)
            ;
        } catch (\Throwable $throwable) {
            $this->fail('The options of the doctrine provider can no longer be read from Configuration::configureOptions(), update this test: '.$throwable->getMessage());
        }

        // The bundle gives a default to every doctrine option it accepts, its own ones included ("retention")
        /** @var array{doctrine: array<string, mixed>} $normalized */
        $normalized = new \ReflectionMethod($bundle, 'normalizeProvidersConfig')->invoke($bundle, ['doctrine' => []]);

        // The keys of the "integrity" block are documented in its section
        $options = array_diff($resolver->getDefinedOptions(), array_keys(DHAuditorBundle::NESTED_INTEGRITY_OPTIONS));

        return array_values(array_unique([...$options, ...array_keys($normalized['doctrine'])]));
    }

    private function page(): string
    {
        return (string) file_get_contents(self::PAGE);
    }
}
