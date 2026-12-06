<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Event;

use DH\Auditor\Configuration;
use DH\AuditorBundle\Controller\ExportController;
use DH\AuditorBundle\Controller\ViewerController;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Access log of the viewer and of the export (opt-in, "viewer.access_log"): one line per request, written once the
 * response is known, so that who read or exported the audit can be told. It is an operational log, not an audit of
 * reads: nothing is written to the audit tables.
 *
 * The request is marked when its controller is resolved, after ViewerEventSubscriber: a request to a disabled viewer is
 * not logged; a request denied by the role checks is, with its status code. The client IP comes from the configured
 * security provider, like the IP of the audit entries. Only the names of the query parameters are logged, except for
 * the parameters of LOGGED_VALUES, whose values are kept when they are plain words: a filter value never reaches the
 * log.
 */
final readonly class ViewerAccessListener
{
    /**
     * Query parameters whose value is logged: formats, enumerations, page numbers and entity names, never a value
     * read from or searched in the audit.
     */
    public const array LOGGED_VALUES = ['anonymize', 'attached', 'entity', 'format', 'origin', 'page', 'sort', 'type', 'what', 'when'];

    /**
     * Value logged in place of the value of the other query parameters.
     */
    public const string HIDDEN_VALUE = '***';

    private const string REQUEST_ATTRIBUTE = '_dh_auditor_access_log';

    public function __construct(
        private Configuration $configuration,
        private ?LoggerInterface $logger = null,
        private ?TokenStorageInterface $tokenStorage = null,
    ) {}

    public function onController(ControllerEvent $event): void
    {
        $controller = $event->getController();
        if (\is_array($controller)) {
            $controller = $controller[0];
        }

        if ($event->isMainRequest() && ($controller instanceof ViewerController || $controller instanceof ExportController)) {
            $event->getRequest()->attributes->set(self::REQUEST_ATTRIBUTE, true);
        }
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$this->logger instanceof LoggerInterface || !$event->isMainRequest() || true !== $request->attributes->get(self::REQUEST_ATTRIBUTE)) {
            return;
        }

        $this->logger->info('Audit viewer request: {route}', [
            'route' => $request->attributes->get('_route'),
            'route_params' => $request->attributes->get('_route_params', []),
            'query' => $this->query($request),
            'status' => $event->getResponse()->getStatusCode(),
            'user' => $this->tokenStorage?->getToken()?->getUserIdentifier(),
            'ip' => $this->clientIp(),
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function query(Request $request): array
    {
        $query = [];
        foreach ($request->query->all() as $name => $value) {
            $name = (string) $name;
            $query[$name] = \in_array($name, self::LOGGED_VALUES, true) && \is_string($value) && 1 === preg_match('/^[\w-]{1,255}$/', $value)
                ? $value
                : self::HIDDEN_VALUE;
        }

        return $query;
    }

    private function clientIp(): ?string
    {
        $securityProvider = $this->configuration->getSecurityProvider();
        if (!\is_callable($securityProvider)) {
            return null;
        }

        $security = $securityProvider();

        return \is_array($security) && \is_string($security[0] ?? null) ? $security[0] : null;
    }
}
