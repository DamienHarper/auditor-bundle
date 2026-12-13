<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Controller;

use DH\Auditor\Auditor;
use DH\Auditor\Mcp\Options;
use DH\Auditor\Mcp\Tool\AuditTools;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Reader\AuditReaderInterface;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Comment;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use DH\AuditorBundle\Controller\McpController;
use PHPUnit\Framework\Attributes\Small;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * The MCP endpoint of the test application (dh_auditor.mcp.http enabled, "email" redacted).
 *
 * @internal
 *
 * @see McpController
 */
#[Small]
final class McpControllerTest extends WebTestCase
{
    use BlogSchemaSetupTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = self::createClient();
        // the roles set below live in the provider of this kernel
        $this->client->disableReboot();

        $this->createAndInitDoctrineProvider();
        $this->configureEntities();
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();
        $this->setupEntities();

        // restrict Author to a role of an in-memory user of the test application
        $entities = $this->provider->getConfiguration()->getEntities();
        $entities[Author::class]['roles']['view'] = ['ROLE_1'];
        $this->provider->getConfiguration()->setEntities($entities);
    }

    public function testAnonymousClientsAreRefused(): void
    {
        $this->call(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);

        $response = $this->client->getResponse();
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('Bearer', $response->headers->get('WWW-Authenticate'));
        $this->assertStringNotContainsString('list_audited_entities', (string) $response->getContent());
    }

    public function testAuthenticatedClientsWithoutTheRequiredRoleAreForbidden(): void
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturnCallback(static fn (mixed $attribute): bool => 'IS_AUTHENTICATED' === $attribute);

        $response = $this->controller($checker)(Request::create('/audit/mcp', 'POST'));

        $this->assertSame(403, $response->getStatusCode(), 'A new token would not help.');
        $this->assertNull($response->headers->get('WWW-Authenticate'));
        $this->assertStringContainsString('Access denied.', (string) $response->getContent());
    }

    public function testClientsAreAskedToAuthenticate(): void
    {
        $anonymous = $this->createStub(AuthorizationCheckerInterface::class);
        $anonymous->method('isGranted')->willReturn(false);

        foreach ([$anonymous, null] as $checker) {
            $response = $this->controller($checker)(Request::create('/audit/mcp', 'POST'));

            $this->assertSame(401, $response->getStatusCode());
            $this->assertSame('Bearer', $response->headers->get('WWW-Authenticate'));
        }
    }

    public function testToolsAreListed(): void
    {
        $this->login('dark.vador', ['ROLE_USER']);
        $result = $this->call(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);

        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->assertSame(['list_audited_entities', 'get_entity_history', 'get_root_history', 'get_transaction', 'search_entries', 'diff_between', 'count_entries'], array_column($result['tools'], 'name'), 'The Doctrine reader can count.');
    }

    public function testValueSearchAndCounts(): void
    {
        $this->login('dark.vador', ['ROLE_USER']);

        $found = $this->call($this->tool('search_entries', ['entities' => ['Post'], 'values' => [['field' => 'title', 'value' => 'Second post']]]));
        $this->assertFalse($found['isError'] ?? false);
        $this->assertSame(['insert'], array_column($found['structuredContent']['entries'], 'type'));
        $this->assertSame('Second post', $found['structuredContent']['entries'][0]['changes']['title']['new']);

        $redacted = $this->call($this->tool('search_entries', ['values' => [['field' => 'email', 'value' => 'john.doe@gmail.com']]]));
        $this->assertTrue($redacted['isError']);
        $this->assertStringContainsString('are redacted: they cannot be searched', (string) $redacted['content'][0]['text']);

        $count = $this->call($this->tool('count_entries', ['entities' => ['Post'], 'types' => ['insert'], 'byDay' => true]));
        $this->assertFalse($count['isError'] ?? false);
        $this->assertSame(4, $count['structuredContent']['entries']);
        $this->assertSame(1, $count['structuredContent']['actions'], 'The four posts are inserted by one flush.');
        $this->assertSame(1, array_sum($count['structuredContent']['by_day']));
    }

    public function testTheClientReadsAsItsUser(): void
    {
        $this->login('dark.vador', ['ROLE_USER']);
        $result = $this->call($this->tool('list_audited_entities', []));
        $this->assertSame([Comment::class, Post::class, Tag::class], array_column($result['structuredContent']['entities'], 'name'), 'Author needs ROLE_1.');

        $denied = $this->call($this->tool('get_entity_history', ['entity' => 'Author', 'id' => '1']));
        $this->assertTrue($denied['isError']);

        $this->login('role1.user', ['ROLE_1']);
        $history = $this->call($this->tool('get_entity_history', ['entity' => 'Author', 'id' => '1']));
        $this->assertFalse($history['isError'] ?? false);
        $entries = $history['structuredContent']['entries'];
        $this->assertNotEmpty($entries);

        $insert = $entries[\count($entries) - 1];
        $this->assertSame('insert', $insert['type']);
        $this->assertSame(['old' => null, 'new' => Options::REDACTED], $insert['changes']['email'], 'The email field is redacted by the configuration.');
        $this->assertSame('John', $insert['changes']['fullname']['new']);
        $this->assertStringNotContainsString('gmail.com', $history['content'][0]['text']);
    }

    public function testDisabledAuditor(): void
    {
        $auditor = self::getContainer()->get(Auditor::class);
        $this->assertInstanceOf(Auditor::class, $auditor);
        $auditor->getConfiguration()->disable();

        $this->login('dark.vador', ['ROLE_USER']);
        $this->call(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);

        $this->assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    /**
     * The endpoint reads through the provider of the container.
     */
    private function createAndInitDoctrineProvider(): void
    {
        $provider = self::getContainer()->get(DoctrineProvider::class);
        $this->assertInstanceOf(DoctrineProvider::class, $provider);
        $this->provider = $provider;
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function tool(string $name, array $arguments): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => (object) $arguments]];
    }

    /**
     * Posts a JSON-RPC message and returns the "result" of the answer, if any.
     *
     * @param array<string, mixed> $message
     *
     * @return array<string, mixed>
     */
    private function call(array $message): array
    {
        $this->client->request('POST', '/audit/mcp', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_MCP_PROTOCOL_VERSION' => '2025-11-25',
        ], json_encode($message, JSON_THROW_ON_ERROR));

        $response = $this->client->getResponse();
        $body = (string) $response->getContent();
        if (str_starts_with((string) $response->headers->get('Content-Type'), 'text/event-stream')) {
            preg_match('/^data: (.+)$/m', $body, $matches);
            $body = $matches[1] ?? '';
        }

        if (200 !== $response->getStatusCode()) {
            return [];
        }

        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('result', $decoded, $body);
        $this->assertIsArray($decoded['result']);

        return $decoded['result'];
    }

    private function controller(?AuthorizationCheckerInterface $checker): McpController
    {
        /** @var Auditor $auditor */
        $auditor = self::getContainer()->get(Auditor::class);

        return new McpController($auditor, new AuditTools($this->createStub(AuditReaderInterface::class)), $checker, 'ROLE_AUDITOR');
    }

    /**
     * @param list<string> $roles
     */
    private function login(string $username, array $roles): void
    {
        $this->client->loginUser(new InMemoryUser($username, '$argon2id$v=19$m=65536,t=4,p=1$g1yZVCS0GJ32k2fFqBBtqw$359jLODXkhqVWtD/rf+CjiNz9r/kIvhJlenPBnW851Y', $roles));
    }
}
