<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\DependencyInjection;

use DH\Auditor\Event\CheckpointCreatedEvent;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\Anchor\NdjsonCheckpointLog;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointKind;
use DH\Auditor\Integrity\CheckpointSigner;
use DH\Auditor\Integrity\SignatureStatus;
use DH\Auditor\Integrity\Timestamp\Rfc3161TimestampAuthority;
use DH\Auditor\Integrity\Timestamp\TimestampAuthorityInterface;
use DH\Auditor\Integrity\Timestamp\TimestampVerifier;
use DH\Auditor\Provider\Doctrine\Configuration as DoctrineProviderConfiguration;
use DH\Auditor\Provider\Doctrine\Persistence\Command\AdoptAuditLogsCommand;
use DH\Auditor\Provider\Doctrine\Persistence\Command\CreateCheckpointCommand;
use DH\Auditor\Provider\Doctrine\Persistence\Command\GenerateIntegrityKeyCommand;
use DH\Auditor\Provider\Doctrine\Persistence\Command\VerifyAuditLogsCommand;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Integrity\FakeTimestampAuthority;
use DH\AuditorBundle\DHAuditorBundle;
use DH\AuditorBundle\Integrity\CheckpointAnchorListener;
use DH\AuditorBundle\Integrity\IntegritySchedule;
use DH\AuditorBundle\Integrity\SealAuditLogsHandler;
use DH\AuditorBundle\Integrity\TimestampHttpClient;
use DH\AuditorBundle\Integrity\VerifyAuditLogsHandler;
use DH\AuditorBundle\Routing\RoutingLoader;
use DH\AuditorBundle\Tests\App\Logger\MemoryLogger;
use DH\AuditorBundle\Tests\Fixtures\Integrity\MemoryCheckpointPublisher;
use DH\AuditorBundle\Viewer\IntegrityStatuses;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Nyholm\BundleTest\TestKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * @internal
 */
#[Small]
final class IntegrityConfigurationTest extends KernelTestCase
{
    /**
     * Definitions captured before private services are removed.
     *
     * @var array<string, array{class: ?string, arguments: array<int|string, mixed>, tags: array<string, mixed>, factory: mixed}>
     */
    private static array $definitions = [];

    public function testIntegrityIsDisabledByDefault(): void
    {
        $this->bootWith(__DIR__.'/../Fixtures/Resources/config/dh_auditor.yaml', withMessenger: true);

        $configuration = self::getContainer()->get(DoctrineProviderConfiguration::class);
        $this->assertInstanceOf(DoctrineProviderConfiguration::class, $configuration);
        $this->assertFalse($configuration->hasIntegrity());
        $this->assertNull($configuration->getCheckpointSigner());
        $this->assertArrayNotHasKey(SealAuditLogsHandler::class, self::$definitions);
        $this->assertArrayNotHasKey(IntegritySchedule::class, self::$definitions);
    }

    public function testABooleanEnablesTheChainOfEveryEntityButThoseOptedOut(): void
    {
        $this->bootWith(__DIR__.'/../Fixtures/Resources/config/integrity/enabled.yaml', withMessenger: false);

        $configuration = self::getContainer()->get(DoctrineProviderConfiguration::class);
        $this->assertInstanceOf(DoctrineProviderConfiguration::class, $configuration);
        $this->assertTrue($configuration->isIntegrityEnabled(Post::class));
        $this->assertFalse($configuration->isIntegrityEnabled(Author::class), 'The "integrity" option of an entity overrides the provider one.');
        $this->assertNull($configuration->getCheckpointSigner());
        $this->assertArrayNotHasKey(IntegritySchedule::class, self::$definitions);
    }

    public function testTheKeysArePassedToTheProviderAndTheScheduleIsRegistered(): void
    {
        $this->bootWith(__DIR__.'/../Fixtures/Resources/config/integrity/scheduled.yaml', withMessenger: true);

        $configuration = self::getContainer()->get(DoctrineProviderConfiguration::class);
        $this->assertInstanceOf(DoctrineProviderConfiguration::class, $configuration);
        $this->assertTrue($configuration->isIntegrityEnabled(Post::class));
        $signer = $configuration->getCheckpointSigner();
        $this->assertInstanceOf(CheckpointSigner::class, $signer);
        $this->assertTrue($signer->canSign());
        $checkpoint = new Checkpoint('post_audit', CheckpointKind::Seal, 1, str_repeat('a', 64), null, createdAt: new \DateTimeImmutable('2026-12-17 12:00:00'));
        $this->assertSame(SignatureStatus::Valid, $signer->verify($signer->sign($checkpoint)), 'The checkpoints are signed with the signing key.');
        $rotated = new CheckpointSigner('Y2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2On9t+vjzi4m6jOZJtZT5Hk0B/cV/nJST30O15QqZhzZw==');
        $this->assertSame(SignatureStatus::Valid, $signer->verify($rotated->sign($checkpoint)), 'The checkpoints of a verify key are accepted.');

        $this->assertArrayHasKey(IntegritySchedule::class, self::$definitions);
        $this->assertSame(['0 * * * *', null], self::$definitions[IntegritySchedule::class]['arguments']);
        $this->assertArrayNotHasKey(VerifyAuditLogsHandler::class, self::$definitions);
        $this->assertSame([], $configuration->getTimestampAuthorities());
        $this->assertFalse(self::getContainer()->has(CheckpointAnchorListener::class), 'Nothing is anchored without "anchor".');
        $this->assertSame([['name' => IntegritySchedule::NAME]], self::$definitions[IntegritySchedule::class]['tags']['scheduler.schedule_provider']);

        $this->assertArrayHasKey(SealAuditLogsHandler::class, self::$definitions);
        $this->assertArrayHasKey('messenger.message_handler', self::$definitions[SealAuditLogsHandler::class]['tags']);
        $this->assertSame([['channel' => 'auditor']], self::$definitions[SealAuditLogsHandler::class]['tags']['monolog.logger'] ?? null);
        $this->assertNull(self::$definitions[SealAuditLogsHandler::class]['arguments'][2], 'No anchored copy to complete without "anchor.path".');
        $this->assertArrayHasKey('messenger.transport.scheduler_'.IntegritySchedule::NAME, self::$definitions);
        $this->assertSame(['viewer'], array_keys(self::$definitions[RoutingLoader::class]['arguments'][1]), 'The routing loader is given the viewer options, never the keys.');
    }

    public function testTheRelativeCertificatePathsAreResolvedAgainstTheProjectDirectory(): void
    {
        $configuration = DHAuditorBundle::createDoctrineProviderConfiguration([
            'integrity_timestamp_trusted_certificates' => ['config/tsa/root.pem', 'C:\tsa\root.pem', 's3://bucket/root.pem'],
            'integrity_timestamp_untrusted_certificates' => ['/etc/tsa/intermediate.pem'],
        ], '/srv/app/');

        $verifier = $configuration->getTimestampVerifier();
        $this->assertInstanceOf(TimestampVerifier::class, $verifier);
        $this->assertSame(['/srv/app/config/tsa/root.pem', 'C:\tsa\root.pem', 's3://bucket/root.pem'], new \ReflectionProperty(TimestampVerifier::class, 'trustedCertificates')->getValue($verifier));
        $this->assertSame(['/etc/tsa/intermediate.pem'], new \ReflectionProperty(TimestampVerifier::class, 'untrustedCertificates')->getValue($verifier));
    }

    public function testTimestampsAnchorAndVerificationAreWired(): void
    {
        $this->bootWith(__DIR__.'/../Fixtures/Resources/config/integrity/phase2.yaml', withMessenger: true);
        $container = self::getContainer();

        $configuration = $container->get(DoctrineProviderConfiguration::class);
        $this->assertInstanceOf(DoctrineProviderConfiguration::class, $configuration);
        $authorities = $configuration->getTimestampAuthorities();
        $this->assertSame(['https://tsa.example.com/tsr', 'other', 'fake'], \array_map(static fn (TimestampAuthorityInterface $authority): string => $authority->getName(), $authorities));
        $this->assertInstanceOf(Rfc3161TimestampAuthority::class, $authorities[0]);
        $this->assertInstanceOf(FakeTimestampAuthority::class, $authorities[2]);
        $this->assertSame('1.2.3.4', new \ReflectionProperty(Rfc3161TimestampAuthority::class, 'policy')->getValue($authorities[1]));
        $this->assertSame('dh_auditor.integrity.timestamp_client', (string) self::$definitions['dh_auditor.integrity.timestamp_authority.0']['arguments'][1]);
        // the HTTP client of the application, decorated
        $this->assertStringStartsWith('http_client', (string) self::$definitions['dh_auditor.integrity.timestamp_client']['arguments'][0], 'The authorities use the HTTP client of the application.');
        $this->assertSame([TimestampHttpClient::class, 'create'], self::$definitions['dh_auditor.integrity.timestamp_client']['factory'], 'With timeouts.');
        $verifier = $configuration->getTimestampVerifier();
        $this->assertInstanceOf(TimestampVerifier::class, $verifier);
        $this->assertTrue($verifier->canVerifyAuthorities(), 'The trusted certificates are passed to the provider.');
        $projectDir = $container->getParameter('kernel.project_dir');
        $this->assertIsString($projectDir);
        $this->assertSame(['/etc/tsa/root.pem', $projectDir.'/config/tsa/root.pem', $projectDir.'/config/tsa/env.pem'], new \ReflectionProperty(TimestampVerifier::class, 'trustedCertificates')->getValue($verifier), 'A relative path is resolved once the environment variables are known.');
        $this->assertSame([$projectDir.'/config/tsa/intermediate.pem'], new \ReflectionProperty(TimestampVerifier::class, 'untrustedCertificates')->getValue($verifier), 'A relative path is resolved against the project directory.');
        $this->assertTrue($configuration->isIntegrityEnabled(Post::class), 'The other options are kept.');

        $listener = $container->get(CheckpointAnchorListener::class);
        $this->assertInstanceOf(CheckpointAnchorListener::class, $listener);
        $this->assertSame([
            ['event' => CheckpointCreatedEvent::class, 'method' => '__invoke', 'priority' => CheckpointAnchorListener::PRIORITY],
            ['event' => CheckpointCreatedEvent::class, 'method' => 'throwFailure', 'priority' => CheckpointAnchorListener::FAILURE_PRIORITY],
        ], self::$definitions[CheckpointAnchorListener::class]['tags']['kernel.event_listener'], 'The copy is made before the listeners of the application, its failure thrown after them.');
        // a relative path, resolved against the project directory
        $path = $container->getParameter('kernel.project_dir').'/var/checkpoints.ndjson';
        @unlink($path);
        // var/ is not part of a fresh checkout
        if (!is_dir(\dirname($path))) {
            mkdir(\dirname($path), 0o777, true);
        }
        touch($path);

        try {
            $checkpoint = new Checkpoint('post_audit', CheckpointKind::Seal, 1, str_repeat('a', 64), null, createdAt: new \DateTimeImmutable('2026-12-17 12:00:00'), id: 7);
            $heard = [];
            $container->get('event_dispatcher')->addListener(CheckpointCreatedEvent::class, static function (CheckpointCreatedEvent $event) use (&$heard): void {
                $heard[] = $event->checkpoint->id;
            });

            try {
                $container->get('event_dispatcher')->dispatch(new CheckpointCreatedEvent($checkpoint));
                $this->fail('The failure of the publisher that cannot be built should be thrown.');
            } catch (\LogicException $logicException) {
                $this->assertSame('The publisher cannot be built.', $logicException->getMessage());
            }

            $this->assertSame([7], $heard, 'A copy that fails does not skip the listeners of the application.');
            $logger = $container->get('logger');
            $this->assertInstanceOf(MemoryLogger::class, $logger);
            $this->assertCount(1, $logger->records('The checkpoint #{checkpoint} of audit table "{table}" could not be copied outside the database: {error}'), 'The failure is logged at once.');
            $publisher = $container->get('app.memory_publisher');
            $this->assertInstanceOf(MemoryCheckpointPublisher::class, $publisher);
            $this->assertSame([$checkpoint], $publisher->published, 'A publisher listed twice publishes once; one that cannot be built fails alone.');
            $this->assertSame([7], \array_map(static fn (Checkpoint $copy): ?int => $copy->id, new NdjsonCheckpointLog($path)->read()), 'The checkpoint is appended to the file of "anchor.path".');
        } finally {
            @unlink($path);
        }

        $this->assertSame(['*/5 * * * *', '0 3 * * *'], self::$definitions[IntegritySchedule::class]['arguments'], 'Seals and verifications share one schedule.');
        $this->assertArrayHasKey(VerifyAuditLogsHandler::class, self::$definitions);
        $this->assertTrue(self::$definitions[VerifyAuditLogsHandler::class]['arguments'][2], 'from_last_seal');
        $this->assertFalse(self::$definitions[VerifyAuditLogsHandler::class]['arguments'][5], 'record');
        $this->assertSame('dh_auditor.integrity.anchor_log', (string) self::$definitions[VerifyAuditLogsHandler::class]['arguments'][3], 'The verification compares with the anchored copy.');
        $this->assertSame('dh_auditor.integrity.anchor_log', (string) self::$definitions[SealAuditLogsHandler::class]['arguments'][2], 'The seals complete the anchored copy.');
        $this->assertSame([['channel' => 'auditor']], self::$definitions[VerifyAuditLogsHandler::class]['tags']['monolog.logger'] ?? null);
    }

    public function testAVerificationMayBeScheduledAlone(): void
    {
        $this->bootWith(__DIR__.'/../Fixtures/Resources/config/integrity/verify_only.yaml', withMessenger: true);

        $this->assertSame([null, '0 3 * * *'], self::$definitions[IntegritySchedule::class]['arguments']);
        $this->assertArrayNotHasKey(SealAuditLogsHandler::class, self::$definitions, 'No seal without "checkpoint.schedule" (nor signing key).');
        $this->assertArrayHasKey(VerifyAuditLogsHandler::class, self::$definitions);
        $this->assertNull(self::$definitions[VerifyAuditLogsHandler::class]['arguments'][3], 'No anchored copy without "anchor.path".');
    }

    public function testTheViewerTellsAVerificationLateAfterTheVerifySchedule(): void
    {
        // a web host with the verify keys alone: it does not run the schedule, but tells from it whether a run is missing
        $this->bootWith(__DIR__.'/../Fixtures/Resources/config/integrity/verify_viewer.yaml', withMessenger: true);

        $this->assertSame('0 3 * * *', self::$definitions[IntegrityStatuses::class]['arguments'][2]);
    }

    public function testAVerificationThatRecordsNothingIsNeverLate(): void
    {
        $this->bootWith(__DIR__.'/../Fixtures/Resources/config/integrity/verify_viewer_unrecorded.yaml', withMessenger: true);

        $this->assertNull(self::$definitions[IntegrityStatuses::class]['arguments'][2]);
    }

    public function testASingleVerifyKeyMayBeAString(): void
    {
        $this->bootWith(__DIR__.'/../Fixtures/Resources/config/integrity/verify_key_string.yaml', withMessenger: false);

        $configuration = self::getContainer()->get(DoctrineProviderConfiguration::class);
        $this->assertInstanceOf(DoctrineProviderConfiguration::class, $configuration);
        $signer = $configuration->getCheckpointSigner();
        $this->assertInstanceOf(CheckpointSigner::class, $signer);
        $checkpoint = new Checkpoint('post_audit', CheckpointKind::Seal, 1, str_repeat('a', 64), null, createdAt: new \DateTimeImmutable('2026-12-17 12:00:00'));
        $rotated = new CheckpointSigner('Y2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2On9t+vjzi4m6jOZJtZT5Hk0B/cV/nJST30O15QqZhzZw==');
        $this->assertSame(SignatureStatus::Valid, $signer->verify($rotated->sign($checkpoint)));
    }

    public function testTheOptionsMayComeFromTheEnvironment(): void
    {
        $env = [
            'AUDITOR_TEST_INTEGRITY' => 'true',
            'AUDITOR_TEST_SIGNING_KEY' => 'YmJiYmJiYmJiYmJiYmJiYmJiYmJiYmJiYmJiYmJiYmIt8EEl8AFa+0fOhTrvh3IJT/lJjBTLG54SlzwpJ9oPpg==',
            'AUDITOR_TEST_VERIFY_KEYS' => 'p/bfr484uJuozmSbWU+R5NAf3Ff5yUk99DteUKmYc2c=',
            'AUDITOR_TEST_SCHEDULE' => '0 * * * *',
        ];
        foreach ($env as $name => $value) {
            $_ENV[$name] = $_SERVER[$name] = $value;
        }

        try {
            $this->bootWith(__DIR__.'/../Fixtures/Resources/config/integrity/env.yaml', withMessenger: true);

            $configuration = self::getContainer()->get(DoctrineProviderConfiguration::class);
            $this->assertInstanceOf(DoctrineProviderConfiguration::class, $configuration);
            $this->assertTrue($configuration->isIntegrityEnabled(Post::class));
            $signer = $configuration->getCheckpointSigner();
            $this->assertInstanceOf(CheckpointSigner::class, $signer);
            $checkpoint = new Checkpoint('post_audit', CheckpointKind::Seal, 1, str_repeat('a', 64), null, createdAt: new \DateTimeImmutable('2026-12-17 12:00:00'));
            $rotated = new CheckpointSigner('Y2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2On9t+vjzi4m6jOZJtZT5Hk0B/cV/nJST30O15QqZhzZw==');
            $this->assertSame(SignatureStatus::Valid, $signer->verify($rotated->sign($checkpoint)), 'The verify keys of a csv variable are read.');
            $this->assertArrayHasKey(IntegritySchedule::class, self::$definitions);

            self::ensureKernelShutdown();
            $this->bootWith(__DIR__.'/../Fixtures/Resources/config/integrity/env_shorthand.yaml', withMessenger: false);
            $configuration = self::getContainer()->get(DoctrineProviderConfiguration::class);
            $this->assertInstanceOf(DoctrineProviderConfiguration::class, $configuration);
            $this->assertTrue($configuration->isIntegrityEnabled(Post::class));

            // one verify key in a variable
            self::ensureKernelShutdown();
            $this->bootWith(__DIR__.'/../Fixtures/Resources/config/integrity/env_single_key.yaml', withMessenger: false);
            $configuration = self::getContainer()->get(DoctrineProviderConfiguration::class);
            $this->assertInstanceOf(DoctrineProviderConfiguration::class, $configuration);
            $signer = $configuration->getCheckpointSigner();
            $this->assertInstanceOf(CheckpointSigner::class, $signer);
            $this->assertSame(SignatureStatus::Valid, $signer->verify($rotated->sign($checkpoint)), 'A single verify key of a variable is read.');
        } finally {
            foreach (array_keys($env) as $name) {
                unset($_ENV[$name], $_SERVER[$name]);
            }
        }
    }

    public function testTheIntegrityCommandsAreRegistered(): void
    {
        $this->bootWith(__DIR__.'/../Fixtures/Resources/config/integrity/enabled.yaml', withMessenger: false);

        $this->assertInstanceOf(KernelInterface::class, self::$kernel);
        $application = new Application(self::$kernel);
        foreach (['audit:verify' => VerifyAuditLogsCommand::class, 'audit:checkpoint' => CreateCheckpointCommand::class, 'audit:integrity:keygen' => GenerateIntegrityKeyCommand::class, 'audit:integrity:adopt' => AdoptAuditLogsCommand::class] as $name => $class) {
            $this->assertTrue($application->has($name), $name);
            $command = $application->get($name);
            $this->assertInstanceOf($class, $command instanceof LazyCommand ? $command->getCommand() : $command);
        }
    }

    public function testAnInvalidSigningKeyIsRefusedWhenTheProviderIsBuilt(): void
    {
        $this->bootWith(__DIR__.'/../Fixtures/Resources/config/integrity/invalid_signing_key.yaml', withMessenger: false);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('The integrity signing key must be a base64 encoded Ed25519 secret key');

        self::getContainer()->get(DoctrineProviderConfiguration::class);
    }

    #[DataProvider('provideInvalidIntegrityConfigFailsAtContainerBuildCases')]
    public function testInvalidIntegrityConfigFailsAtContainerBuild(string $config, string $expectedMessage): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains($expectedMessage);

        $this->bootWith(__DIR__.'/../Fixtures/Resources/config/integrity/'.$config.'.yaml', withMessenger: false);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideInvalidIntegrityConfigFailsAtContainerBuildCases(): iterable
    {
        yield 'not an array' => ['not_an_array', 'The "integrity" option of the doctrine provider must be a boolean or an array with "enabled", "signing_key", "verify_keys", "checkpoint", "timestamp", "anchor" and/or "verify" keys, string given.'];

        yield 'unknown option' => ['unknown_option', 'Unknown "integrity" option(s) "key" for the doctrine provider'];

        yield 'enabled not boolean' => ['enabled_not_boolean', 'The "integrity.enabled" option of the doctrine provider must be a boolean, string given.'];

        yield 'signing key not a string' => ['signing_key_not_string', 'The "integrity.signing_key" option of the doctrine provider must be a base64 Ed25519 secret key (see "audit:integrity:keygen").'];

        yield 'verify keys not a list' => ['verify_keys_not_list', 'The "integrity.verify_keys" option of the doctrine provider must be a list of base64 Ed25519 public keys.'];

        yield 'checkpoint not an array' => ['checkpoint_not_array', 'The "integrity.checkpoint" option of the doctrine provider must be an array with a "schedule" key.'];

        yield 'invalid verify keys' => ['invalid_verify_keys', 'The "integrity.verify_keys" option of the doctrine provider must be a list of base64 Ed25519 public keys.'];

        yield 'invalid cron expression' => ['invalid_schedule', 'The "integrity.checkpoint.schedule" option of the doctrine provider must be a valid cron expression, "every hour" given.'];

        yield 'flat provider option' => ['flat_signing_key', 'The "integrity_signing_key" option of the doctrine provider is set as "integrity.signing_key".'];

        yield 'timestamp not an array' => ['timestamp_not_array', 'The "integrity.timestamp" option of the doctrine provider must be an array with "authorities", "trusted_certificates" and/or "untrusted_certificates" keys.'];

        yield 'authority without url' => ['authority_without_url', 'A timestamp authority of the doctrine provider needs a "url" or a "service".'];

        yield 'authority with a service and a url' => ['authority_service_and_url', 'A timestamp authority of the doctrine provider given as a "service" takes no other key: the service sets them.'];

        yield 'invalid certificates' => ['invalid_certificates', 'The "integrity.timestamp.trusted_certificates" option of the doctrine provider must be a list of paths to PEM files.'];

        yield 'anchor not an array' => ['anchor_not_array', 'The "integrity.anchor" option of the doctrine provider must be an array with "path" and/or "publishers" keys.'];

        yield 'invalid publishers' => ['invalid_publishers', 'The "integrity.anchor.publishers" option of the doctrine provider must be a list of service IDs.'];

        yield 'verify not an array' => ['verify_not_array', 'The "integrity.verify" option of the doctrine provider must be an array with "schedule", "from_last_seal" and/or "record" keys.'];

        yield 'from_last_seal not a boolean' => ['from_last_seal_not_boolean', 'The "integrity.verify.from_last_seal" option of the doctrine provider must be a boolean, string given.'];

        yield 'record not a boolean' => ['record_not_boolean', 'The "integrity.verify.record" option of the doctrine provider must be a boolean, string given.'];

        yield 'invalid verify schedule' => ['invalid_verify_schedule', 'The "integrity.verify.schedule" option of the doctrine provider must be a valid cron expression, "every night" given.'];

        yield 'flat timestamp authorities' => ['flat_timestamp_authorities', 'The "integrity_timestamp_authorities" option of the doctrine provider is set as "integrity.timestamp.authorities".'];

        yield 'unknown verify option' => ['verify_unknown_key', 'The "integrity.verify" option of the doctrine provider must be an array with "schedule", "from_last_seal" and/or "record" keys.'];

        yield 'unknown timestamp option' => ['timestamp_unknown_key', 'The "integrity.timestamp" option of the doctrine provider must be an array with "authorities", "trusted_certificates" and/or "untrusted_certificates" keys.'];

        yield 'authorities not a list' => ['authorities_not_list', 'The "integrity.timestamp.authorities" option of the doctrine provider must be a list of URLs, of "{url, policy, name}" or of "{service}".'];

        yield 'unknown authority option' => ['authority_unknown_key', 'The "integrity.timestamp.authorities" option of the doctrine provider must be a list of URLs, of "{url, policy, name}" or of "{service}".'];

        yield 'authority policy not a string' => ['authority_policy_not_string', 'The "policy" of a timestamp authority of the doctrine provider must be a non-empty string.'];

        yield 'authority with an empty url' => ['authority_empty_url', 'The "url" of a timestamp authority of the doctrine provider must be a non-empty string.'];

        yield 'authority with a service and a name' => ['authority_service_and_name', 'A timestamp authority of the doctrine provider given as a "service" takes no other key: the service sets them.'];

        yield 'authority with a service and a policy' => ['authority_service_and_policy', 'A timestamp authority of the doctrine provider given as a "service" takes no other key: the service sets them.'];

        yield 'unknown anchor option' => ['anchor_unknown_key', 'The "integrity.anchor" option of the doctrine provider must be an array with "path" and/or "publishers" keys.'];

        yield 'empty anchor path' => ['anchor_empty_path', 'The "integrity.anchor.path" option of the doctrine provider must be the path of a file.'];

        yield 'anchor path not a string' => ['anchor_path_not_string', 'The "integrity.anchor.path" option of the doctrine provider must be the path of a file.'];

        yield 'schedule without signing key' => ['schedule_without_key', 'The "integrity.checkpoint.schedule" option of the doctrine provider needs "integrity.signing_key"'];
    }

    /**
     * @internal used by the capturing compiler pass
     *
     * @param array<int|string, mixed> $arguments
     * @param array<string, mixed>     $tags
     */
    public static function capture(string $id, ?string $class, array $arguments, array $tags, mixed $factory = null): void
    {
        self::$definitions[$id] = ['class' => $class, 'arguments' => $arguments, 'tags' => $tags, 'factory' => $factory];
    }

    #[\Override]
    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    #[\Override]
    protected static function createKernel(array $options = []): KernelInterface
    {
        /**
         * @var TestKernel $kernel
         */
        $kernel = parent::createKernel($options);
        $kernel->addTestBundle(DHAuditorBundle::class);
        $kernel->handleOptions($options);

        return $kernel;
    }

    private function bootWith(string $configFile, bool $withMessenger): void
    {
        self::$definitions = [];

        self::bootKernel(['config' => static function (TestKernel $kernel) use ($configFile, $withMessenger): void {
            $kernel->setClearCacheAfterShutdown(true);
            $kernel->addTestBundle(DoctrineBundle::class);
            $kernel->addTestBundle(SecurityBundle::class);
            $kernel->addTestBundle(TwigBundle::class);
            $kernel->addTestConfig($configFile);
            $kernel->addTestConfig(__DIR__.'/../Fixtures/Resources/config/doctrine.yaml');
            $kernel->addTestConfig(__DIR__.'/../Fixtures/Resources/config/security.yaml');
            if ($withMessenger) {
                $kernel->addTestConfig(__DIR__.'/../Fixtures/Resources/config/retention/messenger.yaml');
            }

            $kernel->addTestCompilerPass(new class implements CompilerPassInterface {
                public function process(ContainerBuilder $container): void
                {
                    foreach ([RoutingLoader::class, SealAuditLogsHandler::class, VerifyAuditLogsHandler::class, CheckpointAnchorListener::class, IntegritySchedule::class, IntegrityStatuses::class, 'messenger.transport.scheduler_'.IntegritySchedule::NAME, 'dh_auditor.integrity.timestamp_client', 'dh_auditor.integrity.timestamp_authority.0'] as $id) {
                        if ($container->hasDefinition($id)) {
                            $definition = $container->getDefinition($id);
                            IntegrityConfigurationTest::capture($id, $definition->getClass(), $definition->getArguments(), $definition->getTags(), $definition->getFactory());
                        }
                    }
                }
            }, PassConfig::TYPE_BEFORE_REMOVING);
        }]);
    }
}
