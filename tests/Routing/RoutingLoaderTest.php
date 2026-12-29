<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Routing;

use DH\AuditorBundle\Controller\ExportController;
use DH\AuditorBundle\Controller\McpController;
use DH\AuditorBundle\Controller\RevertController;
use DH\AuditorBundle\Controller\ViewerController;
use DH\AuditorBundle\Routing\RoutingLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Loader\AttributeClassLoader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * @internal
 *
 * @see RoutingLoader
 */
#[Small]
final class RoutingLoaderTest extends TestCase
{
    public function testExportAndViewerRoutesAreLoadedWhenViewerIsEnabled(): void
    {
        $routes = $this->createRoutingLoader(true)->load('.', 'auditor');

        $this->assertSame(['dh_auditor_export', 'dh_auditor_list_audits'], array_keys($routes->all()));
    }

    #[DataProvider('provideNoRouteIsLoadedWhenViewerIsDisabledCases')]
    public function testNoRouteIsLoadedWhenViewerIsDisabled(mixed $viewerConfiguration): void
    {
        $routes = $this->createRoutingLoader($viewerConfiguration)->load('.', 'auditor');

        $this->assertCount(0, $routes, 'The export endpoint must not be exposed when the viewer is disabled.');
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideNoRouteIsLoadedWhenViewerIsDisabledCases(): iterable
    {
        yield 'false' => [false];

        yield 'array, disabled' => [['enabled' => false]];

        yield 'array, no enabled key' => [[]];
    }

    public function testMcpRouteHasItsOwnSwitch(): void
    {
        $routes = $this->createRoutingLoader(false, true)->load('.', 'auditor');

        $this->assertSame([RoutingLoader::MCP_ROUTE], array_keys($routes->all()), 'The MCP endpoint does not depend on the viewer.');
        $route = $routes->get(RoutingLoader::MCP_ROUTE);
        $this->assertInstanceOf(Route::class, $route);
        $this->assertSame('/audit/mcp', $route->getPath());
        $this->assertSame(McpController::class, $route->getDefault('_controller'));
        $this->assertSame(['GET', 'POST', 'DELETE'], $route->getMethods());

        $this->assertSame(['dh_auditor_export', 'dh_auditor_list_audits', RoutingLoader::MCP_ROUTE], array_keys($this->createRoutingLoader(true, true)->load('.', 'auditor')->all()));
    }

    public function testTheRevertRouteNeedsItsRole(): void
    {
        $viewer = ['enabled' => true];
        $this->assertNull($this->createRoutingLoader($viewer)->load('.', 'auditor')->get(RevertController::ROUTE));
        $this->assertNull($this->createRoutingLoader($viewer + ['revert_role' => null])->load('.', 'auditor')->get(RevertController::ROUTE));
        $this->assertNull($this->createRoutingLoader(['enabled' => false, 'revert_role' => 'ROLE_REVERT'])->load('.', 'auditor')->get(RevertController::ROUTE));
        $this->assertInstanceOf(Route::class, $this->createRoutingLoader($viewer + ['revert_role' => 'ROLE_REVERT'])->load('.', 'auditor')->get(RevertController::ROUTE));
    }

    private function createRoutingLoader(mixed $viewerConfiguration, bool $mcpHttpEnabled = false): RoutingLoader
    {
        $attributeLoader = $this->createStub(AttributeClassLoader::class);
        $attributeLoader->method('load')->willReturnCallback(static function (mixed $class): RouteCollection {
            $collection = new RouteCollection();
            match ($class) {
                ExportController::class => $collection->add('dh_auditor_export', new Route('/audit/export')),
                RevertController::class => $collection->add(RevertController::ROUTE, new Route('/audit/transaction/{hash}/revert')),
                ViewerController::class => $collection->add('dh_auditor_list_audits', new Route('/audit')),
                default => null,
            };

            return $collection;
        });

        return new RoutingLoader($attributeLoader, ['viewer' => $viewerConfiguration], $mcpHttpEnabled);
    }
}
