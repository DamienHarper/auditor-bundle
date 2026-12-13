<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Routing;

use DH\Auditor\Provider\Doctrine\Configuration;
use DH\AuditorBundle\Controller\ExportController;
use DH\AuditorBundle\Controller\McpController;
use DH\AuditorBundle\Controller\ViewerController;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Routing\Loader\AttributeClassLoader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

#[AutoconfigureTag('routing.loader')]
final class RoutingLoader extends Loader
{
    public const string MCP_ROUTE = 'dh_auditor_mcp';

    private bool $isLoaded = false;

    public function __construct(
        private readonly AttributeClassLoader $attributeRouteControllerLoader,
        private readonly array $configuration,
        private readonly bool $mcpHttpEnabled = false,
    ) {
        parent::__construct();
    }

    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        if ($this->isLoaded) {
            throw new \RuntimeException('Do not add the "audit" loader twice');
        }

        $routeCollection = new RouteCollection();

        // The export endpoint exposes the same data as the viewer, so it shares its on/off switch:
        // applications that disabled the viewer never get an /audit/export route they did not secure.
        if (Configuration::isViewerEnabledInConfig($this->configuration['viewer'])) {
            // Export routes must be added first so /audit/export takes priority over /audit/{entity}.
            $routeCollection->addCollection($this->attributeRouteControllerLoader->load(ExportController::class));
            $routeCollection->addCollection($this->attributeRouteControllerLoader->load(ViewerController::class));
        }

        // The MCP endpoint has its own switch (dh_auditor.mcp.http) and checks the role of the client itself.
        if ($this->mcpHttpEnabled) {
            $routeCollection->add(self::MCP_ROUTE, new Route('/audit/mcp', ['_controller' => McpController::class], methods: ['GET', 'POST', 'DELETE']));
        }

        $this->isLoaded = true;

        return $routeCollection;
    }

    public function supports(mixed $resource, ?string $type = null): bool
    {
        return 'auditor' === $type;
    }
}
