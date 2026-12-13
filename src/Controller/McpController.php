<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Controller;

use DH\Auditor\Auditor;
use DH\Auditor\Mcp\AuditorMcpServer;
use DH\Auditor\Mcp\Tool\AuditTools;
use DH\AuditorBundle\Tests\Controller\McpControllerTest;
use Mcp\Server\Transport\StreamableHttpTransport;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * The read-only MCP server of the audit log over Streamable HTTP, without session: each request is served on its own.
 *
 * The route sits behind the firewall of the application, which authenticates the client (an access token, for
 * instance): an anonymous client gets 401 with "WWW-Authenticate: Bearer", an authenticated one without the required
 * role 403, and the server reads as the user.
 *
 * @see McpControllerTest
 */
final readonly class McpController
{
    public function __construct(
        private Auditor $auditor,
        private AuditTools $tools,
        private ?AuthorizationCheckerInterface $authorizationChecker,
        private string $requiredRole,
        private ?LoggerInterface $logger = null,
    ) {}

    public function __invoke(Request $request): Response
    {
        if (!$this->auditor->getConfiguration()->enabled) {
            throw new NotFoundHttpException();
        }

        if (!$this->authorizationChecker instanceof AuthorizationCheckerInterface || !$this->authorizationChecker->isGranted($this->requiredRole)) {
            // an authenticated client without the required role is refused for good: 401 would make it ask for a new token
            if ($this->authorizationChecker?->isGranted('IS_AUTHENTICATED')) {
                return new JsonResponse(
                    ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32_001, 'message' => 'Access denied.']],
                    Response::HTTP_FORBIDDEN,
                );
            }

            return new JsonResponse(
                ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32_001, 'message' => 'Authentication required.']],
                Response::HTTP_UNAUTHORIZED,
                ['WWW-Authenticate' => 'Bearer'],
            );
        }

        $factory = new Psr17Factory();
        $psrRequest = new PsrHttpFactory($factory, $factory, $factory, $factory)->createRequest($request);

        $builder = AuditorMcpServer::builder($this->tools);
        if ($this->logger instanceof LoggerInterface) {
            $builder->setLogger($this->logger);
        }

        // host and origin checks belong to the application (framework.trusted_hosts) and its firewall
        $response = $builder->build()->run(new StreamableHttpTransport($psrRequest, $factory, $factory, $this->logger, []));

        return new HttpFoundationFactory()->createResponse($response);
    }
}
