<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Command;

use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Comment;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use DH\AuditorBundle\Command\McpServerCommand;
use PHPUnit\Framework\Attributes\Small;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * The audit:mcp command of the test application, driven over stdio as an MCP client does.
 *
 * @internal
 */
#[Small]
final class McpServerCommandTest extends KernelTestCase
{
    use BlogSchemaSetupTrait;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();

        $this->createAndInitDoctrineProvider();
        $this->configureEntities();
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();
        $this->setupEntities();

        $entities = $this->provider->getConfiguration()->getEntities();
        $entities[Author::class]['roles']['view'] = ['ROLE_1'];
        $this->provider->getConfiguration()->setEntities($entities);
    }

    public function testWithoutUserOnlyEntitiesWithoutRolesAreRead(): void
    {
        [$status, $responses] = $this->exchange([]);

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertSame([Comment::class, Post::class, Tag::class], array_column($responses[2]['result']['structuredContent']['entities'], 'name'));
    }

    public function testTheServerReadsAsTheGivenUser(): void
    {
        [$status, $responses] = $this->exchange(['--user' => 'role1.user']);

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertSame([Author::class, Comment::class, Post::class, Tag::class], array_column($responses[2]['result']['structuredContent']['entities'], 'name'));

        $tokenStorage = self::getContainer()->get('security.token_storage');
        $this->assertInstanceOf(TokenStorageInterface::class, $tokenStorage);
        $this->assertNull($tokenStorage->getToken(), 'The token is removed when the server stops.');
    }

    public function testUnknownUser(): void
    {
        $command = self::getContainer()->get(McpServerCommand::class);
        $this->assertInstanceOf(McpServerCommand::class, $command);
        $tester = new CommandTester($command);

        $this->assertSame(Command::FAILURE, $tester->execute(['--user' => 'nobody']));
        $this->assertStringContainsString('User "nobody" not found.', $tester->getDisplay());
    }

    /**
     * Runs the command on an initialization and a call of list_audited_entities, returns its status and the responses.
     *
     * @param array<string, string> $options
     *
     * @return array{int, array<int, array<string, mixed>>}
     */
    private function exchange(array $options): array
    {
        $input = fopen('php://memory', 'w+');
        $file = tempnam(sys_get_temp_dir(), 'audit-mcp');
        \assert(false !== $input && false !== $file);
        $output = fopen($file, 'w');
        \assert(false !== $output);

        foreach ([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-11-25', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1.0']]],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'list_audited_entities', 'arguments' => new \stdClass()]],
        ] as $message) {
            fwrite($input, json_encode($message, JSON_THROW_ON_ERROR)."\n");
        }

        rewind($input);

        $command = self::getContainer()->get(McpServerCommand::class);
        $this->assertInstanceOf(McpServerCommand::class, $command);
        $command->setStreams($input, $output);
        $status = new CommandTester($command)->execute($options);

        $responses = [];
        foreach (explode("\n", (string) file_get_contents($file)) as $line) {
            if ('' !== mb_trim($line)) {
                $response = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                $this->assertIsArray($response);
                if (\is_int($response['id'] ?? null)) {
                    $responses[$response['id']] = $response;
                }
            }
        }

        unlink($file);

        return [$status, $responses];
    }

    private function createAndInitDoctrineProvider(): void
    {
        $provider = self::getContainer()->get(DoctrineProvider::class);
        $this->assertInstanceOf(DoctrineProvider::class, $provider);
        $this->provider = $provider;
    }
}
