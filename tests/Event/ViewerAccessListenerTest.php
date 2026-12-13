<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Event;

use DH\Auditor\Configuration;
use DH\Auditor\Provider\Doctrine\Configuration as DoctrineProviderConfiguration;
use DH\AuditorBundle\Controller\ExportController;
use DH\AuditorBundle\Controller\ViewerController;
use DH\AuditorBundle\Event\ViewerAccessListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * @internal
 */
#[Small]
final class ViewerAccessListenerTest extends TestCase
{
    private const string VIEWER = ViewerController::class.'::listAuditsAction';

    private const string EXPORT = ExportController::class.'::exportAction';

    /**
     * @var list<array{string, string|\Stringable, array<mixed>}>
     */
    private array $records = [];

    public function testARequestOfTheViewerIsLoggedWithItsStatus(): void
    {
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('dark.vador', null), 'main'));

        $request = $this->request('/audit/App-Entity-Post/1', ViewerController::class.'::showEntityStreamAction', ['what' => 'update']);
        $request->attributes->set('_route', 'dh_auditor_show_entity_stream');
        $request->attributes->set('_route_params', ['entity' => 'App-Entity-Post', 'id' => '1']);

        $this->handle($this->listener('192.168.1.42', $tokenStorage), $request);

        $this->assertCount(1, $this->records);
        [$level, $message, $context] = $this->records[0];
        $this->assertSame('info', $level);
        $this->assertSame('Audit viewer request: {route}', $message);
        $this->assertSame([
            'route' => 'dh_auditor_show_entity_stream',
            'route_params' => ['entity' => 'App-Entity-Post', 'id' => '1'],
            'query' => ['what' => 'update'],
            'unknown_params' => 0,
            'status' => 200,
            'user' => 'dark.vador',
            'impersonator' => null,
            'ip' => '192.168.1.42',
        ], $context);
    }

    public function testADeniedExportWithoutUserIsLogged(): void
    {
        $request = $this->request('/audit/export', self::EXPORT, ['format' => 'csv', 'entity' => 'App-Entity-User']);
        $request->attributes->set('_route', 'dh_auditor_export');

        $this->handle($this->listener(null), $request, new Response(status: Response::HTTP_FORBIDDEN));

        $this->assertCount(1, $this->records);
        $context = $this->records[0][2];
        $this->assertSame('dh_auditor_export', $context['route']);
        $this->assertSame(['format' => 'csv', 'entity' => 'App-Entity-User'], $context['query']);
        $this->assertSame(403, $context['status']);
        $this->assertNull($context['user']);
        $this->assertNull($context['ip']);
    }

    public function testTheImpersonatorIsLogged(): void
    {
        $original = new UsernamePasswordToken(new InMemoryUser('admin', null), 'main');
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new SwitchUserToken(new InMemoryUser('bob', null), 'main', [], $original));

        $this->handle($this->listener(null, $tokenStorage), $this->request('/audit', self::VIEWER));

        $this->assertSame('bob', $this->records[0][2]['user']);
        $this->assertSame('admin', $this->records[0][2]['impersonator']);
    }

    public function testOnlyTheKnownParametersAreLoggedAndOnlyTheirClosedSetValues(): void
    {
        $request = $this->request('/audit/export', self::EXPORT, [
            'format' => 'csv',
            'anonymize' => '1',
            'page' => '2',
            'sort' => 'count_desc',
            'origin' => 'console',
            'when' => '30',
            'who' => '42',
            'field' => 'email',
            'id' => '1',
            'from' => '2026-01-01',
            'type' => 'jdoe_salary',
            'what' => ['update'],
            'entity' => 'App-Entity-Unknown',
            'q' => 'john.doe@example.com',
            'john_doe@example_com' => '',
        ]);

        $this->handle($this->listener(null), $request);

        $this->assertSame([
            'format' => 'csv',
            'anonymize' => '1',
            'page' => '2',
            'sort' => 'count_desc',
            'origin' => 'console',
            'when' => '30',
            'who' => '***',
            'field' => '***',
            'id' => '***',
            'from' => '***',
            'type' => '***',
            'what' => '***',
            'entity' => '***',
        ], $this->records[0][2]['query']);
        $this->assertSame(2, $this->records[0][2]['unknown_params']);
    }

    #[DataProvider('provideAValueOutsideItsSetIsHiddenCases')]
    public function testAValueOutsideItsSetIsHidden(string $name, string $value): void
    {
        $this->handle($this->listener(null), $this->request('/audit', self::VIEWER, [$name => $value]));

        $this->assertSame([$name => '***'], $this->records[0][2]['query']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideAValueOutsideItsSetIsHiddenCases(): iterable
    {
        yield 'format' => ['format', 'xml'];

        yield 'anonymize' => ['anonymize', 'yes'];

        yield 'attached' => ['attached', '2'];

        yield 'what' => ['what', 'read'];

        yield 'origin' => ['origin', 'cron'];

        yield 'when' => ['when', '31'];

        yield 'sort' => ['sort', 'random'];

        yield 'page with a trailing newline' => ['page', "2\n"];

        yield 'page too long' => ['page', '1234567890'];

        yield 'details' => ['details', '01JABCDEFGHJKMNPQRSTVWXYZ0'];
    }

    public function testTheIpComesFromTheSecurityProvider(): void
    {
        $this->handle($this->listener('192.168.1.0'), $this->request('/audit', self::VIEWER));

        $this->assertSame('192.168.1.0', $this->records[0][2]['ip']);
    }

    public function testTheIpIsNullWithoutSecurityProvider(): void
    {
        $listener = new ViewerAccessListener(new Configuration(['enabled' => true, 'timezone' => 'UTC']), $this->providerConfiguration(), $this->logger());

        $this->handle($listener, $this->request('/audit', self::VIEWER));

        $this->assertNull($this->records[0][2]['ip']);
    }

    public function testTheIpIsNullWhenTheSecurityProviderGivesNone(): void
    {
        $configuration = new Configuration(['enabled' => true, 'timezone' => 'UTC'])->setSecurityProvider(static fn (): string => '192.168.1.42');

        $this->handle(new ViewerAccessListener($configuration, $this->providerConfiguration(), $this->logger()), $this->request('/audit', self::VIEWER));

        $this->assertNull($this->records[0][2]['ip']);
    }

    #[DataProvider('provideTheControllersOfTheViewerAreRecognizedCases')]
    public function testTheControllersOfTheViewerAreRecognized(mixed $controller): void
    {
        $request = Request::create('/audit');
        $request->attributes->set('_controller', $controller);

        $this->handle($this->listener(null), $request);

        $this->assertCount(1, $this->records);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideTheControllersOfTheViewerAreRecognizedCases(): iterable
    {
        yield 'viewer string' => [self::VIEWER];

        yield 'export string' => [self::EXPORT];

        yield 'viewer array' => [[ViewerController::class, 'listAuditsAction']];

        yield 'viewer instance' => [[new \ReflectionClass(ViewerController::class)->newInstanceWithoutConstructor(), 'listAuditsAction']];

        yield 'export instance' => [new \ReflectionClass(ExportController::class)->newInstanceWithoutConstructor()];
    }

    #[DataProvider('provideOtherControllersAreNotLoggedCases')]
    public function testOtherControllersAreNotLogged(mixed $controller): void
    {
        $request = Request::create('/');
        $request->attributes->set('_controller', $controller);

        $this->handle($this->listener(null), $request);

        $this->assertSame([], $this->records);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideOtherControllersAreNotLoggedCases(): iterable
    {
        yield 'none' => [null];

        yield 'other class' => [self::class.'::testOtherControllersAreNotLogged'];

        yield 'class prefixed with a viewer class' => [ViewerController::class.'Decorated::listAuditsAction'];

        yield 'closure' => [static fn (): null => null];
    }

    public function testSubRequestsAreNotLogged(): void
    {
        $listener = $this->listener(null);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $request = $this->request('/audit', self::VIEWER);
        $listener->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::SUB_REQUEST));
        $listener->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response()));

        $request = $this->request('/audit', self::VIEWER);
        $listener->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $listener->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::SUB_REQUEST, new Response()));

        $this->assertSame([], $this->records);
    }

    public function testNothingIsLoggedWhileAuditorIsDisabled(): void
    {
        $configuration = new Configuration(['enabled' => false, 'timezone' => 'UTC']);

        $this->handle(new ViewerAccessListener($configuration, $this->providerConfiguration(), $this->logger()), $this->request('/audit', self::VIEWER));

        $this->assertSame([], $this->records);
    }

    public function testNothingHappensWithoutLogger(): void
    {
        $this->handle(new ViewerAccessListener($this->configuration(null), $this->providerConfiguration()), $this->request('/audit/export', self::EXPORT));

        $this->assertSame([], $this->records);
    }

    private function handle(ViewerAccessListener $listener, Request $request, ?Response $response = null): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $listener->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $listener->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response ?? new Response()));
    }

    /**
     * @param array<string, mixed> $query
     */
    private function request(string $uri, string $controller, array $query = []): Request
    {
        $request = Request::create($uri, parameters: $query);
        $request->attributes->set('_controller', $controller);

        return $request;
    }

    private function listener(?string $ip, ?TokenStorage $tokenStorage = null): ViewerAccessListener
    {
        return new ViewerAccessListener($this->configuration($ip), $this->providerConfiguration(), $this->logger(), $tokenStorage);
    }

    private function configuration(?string $ip): Configuration
    {
        return new Configuration(['enabled' => true, 'timezone' => 'UTC'])->setSecurityProvider(static fn (): array => [$ip, 'main']);
    }

    private function providerConfiguration(): DoctrineProviderConfiguration
    {
        return new DoctrineProviderConfiguration(['entities' => ['App\Entity\User' => ['enabled' => true]]]);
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
