<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Event;

use DH\Auditor\Configuration;
use DH\AuditorBundle\Controller\ExportController;
use DH\AuditorBundle\Controller\ViewerController;
use DH\AuditorBundle\Event\ViewerAccessListener;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * @internal
 */
#[Small]
final class ViewerAccessListenerTest extends TestCase
{
    /**
     * @var list<array{string, string|\Stringable, array<mixed>}>
     */
    private array $records = [];

    public function testARequestOfTheViewerIsLoggedWithItsStatus(): void
    {
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('dark.vador', null), 'main'));

        $request = Request::create('/audit/App-Entity-Post/1', parameters: ['what' => 'update']);
        $request->attributes->set('_route', 'dh_auditor_show_entity_stream');
        $request->attributes->set('_route_params', ['entity' => 'App-Entity-Post', 'id' => '1']);

        $this->handle(new ViewerAccessListener($this->configuration('192.168.1.42'), $this->logger(), $tokenStorage), [$this->controller(ViewerController::class), 'showEntityStreamAction'], $request);

        $this->assertCount(1, $this->records);
        [$level, $message, $context] = $this->records[0];
        $this->assertSame('info', $level);
        $this->assertSame('Audit viewer request: {route}', $message);
        $this->assertSame([
            'route' => 'dh_auditor_show_entity_stream',
            'route_params' => ['entity' => 'App-Entity-Post', 'id' => '1'],
            'query' => ['what' => 'update'],
            'status' => 200,
            'user' => 'dark.vador',
            'ip' => '192.168.1.42',
        ], $context);
    }

    public function testADeniedExportWithoutUserIsLogged(): void
    {
        $request = Request::create('/audit/export', parameters: ['format' => 'csv', 'entity' => 'App-Entity-User']);
        $request->attributes->set('_route', 'dh_auditor_export');

        $this->handle(new ViewerAccessListener($this->configuration(null), $this->logger()), [$this->controller(ExportController::class), 'exportAction'], $request, new Response(status: Response::HTTP_FORBIDDEN));

        $this->assertCount(1, $this->records);
        $context = $this->records[0][2];
        $this->assertSame('dh_auditor_export', $context['route']);
        $this->assertSame(['format' => 'csv', 'entity' => 'App-Entity-User'], $context['query']);
        $this->assertSame(403, $context['status']);
        $this->assertNull($context['user']);
        $this->assertNull($context['ip']);
    }

    public function testOnlyTheNamesOfTheFiltersAreLogged(): void
    {
        $request = Request::create('/audit/export', parameters: [
            'format' => 'csv',
            'page' => '2',
            'who' => '42',
            'field' => 'email',
            'id' => '1',
            'from' => '2026-01-01',
            'q' => 'john.doe@example.com',
            'type' => 'a value with spaces',
            'what' => ['update'],
        ]);

        $this->handle(new ViewerAccessListener($this->configuration(null), $this->logger()), [$this->controller(ExportController::class), 'exportAction'], $request);

        $this->assertSame([
            'format' => 'csv',
            'page' => '2',
            'who' => '***',
            'field' => '***',
            'id' => '***',
            'from' => '***',
            'q' => '***',
            'type' => '***',
            'what' => '***',
        ], $this->records[0][2]['query']);
    }

    public function testTheIpComesFromTheSecurityProvider(): void
    {
        $request = Request::create('/audit', server: ['REMOTE_ADDR' => '192.168.1.42']);

        $this->handle(new ViewerAccessListener($this->configuration('192.168.1.0'), $this->logger()), [$this->controller(ViewerController::class), 'listAuditsAction'], $request);

        $this->assertSame('192.168.1.0', $this->records[0][2]['ip']);
    }

    public function testTheIpIsNullWithoutSecurityProvider(): void
    {
        $listener = new ViewerAccessListener(new Configuration(['enabled' => true, 'timezone' => 'UTC']), $this->logger());

        $this->handle($listener, [$this->controller(ViewerController::class), 'listAuditsAction'], Request::create('/audit', server: ['REMOTE_ADDR' => '192.168.1.42']));

        $this->assertNull($this->records[0][2]['ip']);
    }

    public function testTheIpIsNullWhenTheSecurityProviderGivesNone(): void
    {
        $configuration = new Configuration(['enabled' => true, 'timezone' => 'UTC'])->setSecurityProvider(static fn (): string => '192.168.1.42');

        $this->handle(new ViewerAccessListener($configuration, $this->logger()), [$this->controller(ViewerController::class), 'listAuditsAction'], Request::create('/audit'));

        $this->assertNull($this->records[0][2]['ip']);
    }

    public function testOtherControllersAreNotLogged(): void
    {
        $this->handle(new ViewerAccessListener($this->configuration(null), $this->logger()), static fn (): null => null, Request::create('/'));

        $this->assertSame([], $this->records);
    }

    public function testSubRequestsAreNotLogged(): void
    {
        $listener = new ViewerAccessListener($this->configuration(null), $this->logger());
        $request = Request::create('/audit');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $listener->onController(new ControllerEvent($kernel, [$this->controller(ViewerController::class), 'listAuditsAction'], $request, HttpKernelInterface::SUB_REQUEST));
        $listener->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response()));

        $listener->onController(new ControllerEvent($kernel, [$this->controller(ViewerController::class), 'listAuditsAction'], $request, HttpKernelInterface::MAIN_REQUEST));
        $listener->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::SUB_REQUEST, new Response()));

        $this->assertSame([], $this->records);
    }

    public function testNothingHappensWithoutLogger(): void
    {
        $this->handle(new ViewerAccessListener($this->configuration(null)), [$this->controller(ExportController::class), 'exportAction'], Request::create('/audit/export'));

        $this->assertSame([], $this->records);
    }

    private function handle(ViewerAccessListener $listener, callable $controller, Request $request, ?Response $response = null): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $listener->onController(new ControllerEvent($kernel, $controller, $request, HttpKernelInterface::MAIN_REQUEST));
        $listener->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response ?? new Response()));
    }

    private function configuration(?string $ip): Configuration
    {
        return new Configuration(['enabled' => true, 'timezone' => 'UTC'])->setSecurityProvider(static fn (): array => [$ip, 'main']);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function controller(string $class): object
    {
        return new \ReflectionClass($class)->newInstanceWithoutConstructor();
    }

    private function logger(): AbstractLogger
    {
        $records = &$this->records;

        return new class($records) extends AbstractLogger {
            /**
             * @param list<array{string, string|\Stringable, array<mixed>}> $records
             */
            public function __construct(private array &$records) {}

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [(string) $level, $message, $context];
            }
        };
    }
}
