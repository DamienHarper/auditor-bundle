<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Event;

use DH\Auditor\Configuration;
use DH\Auditor\History\BlameOrigin;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Provider\Doctrine\Configuration as DoctrineProviderConfiguration;
use DH\AuditorBundle\Controller\ExportController;
use DH\AuditorBundle\Controller\ViewerController;
use DH\AuditorBundle\Enum\EntitySort;
use DH\AuditorBundle\Helper\UrlHelper;
use DH\AuditorBundle\Viewer\HistoryFilters;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;

/**
 * Access log of the viewer and of the export (opt-in, "viewer.access_log"): one line per request, written once the
 * response is known, so that who read or exported the audit can be told. It is an application log, not an audit of
 * reads: nothing is written to the audit tables.
 *
 * The request is marked as soon as it is routed, before the firewall: a request denied by an access_control rule is
 * logged, as one denied by the view roles of the controller, with its status code. Nothing is logged while auditor
 * is disabled. The client IP comes from the security provider of the auditor configuration, like the IP of the audit
 * entries. Of the query string, only the names the viewer and the export read are logged, and only the values that
 * belong to a closed set (formats, enumerations, page numbers, audited entities): a filter value never reaches the log.
 */
final readonly class ViewerAccessListener
{
    /**
     * Value logged in place of the value of a query parameter that does not belong to a closed set.
     */
    public const string HIDDEN_VALUE = '***';

    /**
     * Query parameters read by the viewer and the export: the others are only counted.
     */
    private const array KNOWN_PARAMETERS = [
        'after', 'anonymize', 'attached', 'blame_id', 'date_from', 'date_to', 'day', 'details', 'entity', 'field', 'format', 'from',
        'id', 'on', 'origin', 'page', 'sort', 'to', 'type', 'user', 'what', 'when', 'who',
    ];

    private const array BOOLEANS = ['0', '1', 'true', 'false'];

    private const array FORMATS = ['ndjson', 'json', 'csv'];

    private const string REQUEST_ATTRIBUTE = '_dh_auditor_access_log';

    public function __construct(
        private Configuration $configuration,
        private DoctrineProviderConfiguration $providerConfiguration,
        private ?LoggerInterface $logger = null,
        private ?TokenStorageInterface $tokenStorage = null,
    ) {}

    public function onRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest() && $this->isViewerController($event->getRequest()->attributes->get('_controller'))) {
            $event->getRequest()->attributes->set(self::REQUEST_ATTRIBUTE, true);
        }
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$this->logger instanceof LoggerInterface || !$event->isMainRequest() || true !== $request->attributes->get(self::REQUEST_ATTRIBUTE) || !$this->configuration->enabled) {
            return;
        }

        [$query, $unknown] = $this->query($request);
        $token = $this->tokenStorage?->getToken();

        $this->logger->info('Audit viewer request: {route}', [
            'route' => $request->attributes->get('_route'),
            'route_params' => $request->attributes->get('_route_params', []),
            'query' => $query,
            'unknown_params' => $unknown,
            'status' => $event->getResponse()->getStatusCode(),
            'user' => $token?->getUserIdentifier(),
            'impersonator' => $token instanceof SwitchUserToken ? $token->getOriginalToken()->getUserIdentifier() : null,
            'ip' => $this->clientIp(),
        ]);
    }

    private function isViewerController(mixed $controller): bool
    {
        if (\is_array($controller)) {
            $controller = $controller[0] ?? null;
        }

        if (\is_object($controller)) {
            return $controller instanceof ViewerController || $controller instanceof ExportController;
        }

        if (!\is_string($controller)) {
            return false;
        }

        $class = explode('::', $controller, 2)[0];

        return ViewerController::class === $class || ExportController::class === $class;
    }

    /**
     * @return array{array<string, string>, int} the logged parameters and the count of the unknown ones
     */
    private function query(Request $request): array
    {
        $query = [];
        $unknown = 0;
        foreach ($request->query->all() as $name => $value) {
            $name = (string) $name;
            if (!\in_array($name, self::KNOWN_PARAMETERS, true)) {
                ++$unknown;

                continue;
            }

            $query[$name] = \is_string($value) && $this->isClosedSetValue($name, $value) ? $value : self::HIDDEN_VALUE;
        }

        return [$query, $unknown];
    }

    private function isClosedSetValue(string $name, string $value): bool
    {
        return match ($name) {
            'anonymize', 'attached' => \in_array($value, self::BOOLEANS, true),
            'format' => \in_array($value, self::FORMATS, true),
            'type', 'what' => TransactionType::tryFrom($value) instanceof TransactionType,
            'origin' => BlameOrigin::tryFrom($value) instanceof BlameOrigin,
            'when' => \in_array($value, array_map(strval(...), HistoryFilters::PERIODS), true),
            'sort' => EntitySort::tryFrom($value) instanceof EntitySort,
            'page' => 1 === preg_match('/^\d{1,9}$/D', $value),
            'entity' => \array_key_exists(UrlHelper::paramToNamespace($value), $this->providerConfiguration->getEntities()),
            default => false,
        };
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
