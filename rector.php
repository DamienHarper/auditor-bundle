<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPublicMethodParameterRector;
use Rector\Symfony\Symfony80\Rector\Class_\RemoveEraseCredentialsRector;

return RectorConfig::configure()
    ->withPaths([__DIR__.'/src', __DIR__.'/tests'])
    ->withSkip([
        __DIR__.'/tests/App/var/*',
        // Messenger resolves the handled message from the first __invoke() parameter.
        RemoveUnusedPublicMethodParameterRector::class => [
            __DIR__.'/src/Retention/PruneAuditLogsHandler.php',
            __DIR__.'/src/Integrity/SealAuditLogsHandler.php',
            __DIR__.'/src/Integrity/VerifyAuditLogsHandler.php',
        ],
        // UserInterface declares the method up to Symfony 7.4.
        RemoveEraseCredentialsRector::class => [
            __DIR__.'/tests/User/UserProviderTest.php',
        ],
    ])
    ->withPhpSets(php84: true)
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        codingStyle: true,
        typeDeclarations: true,
        privatization: true,
        instanceOf: true,
        earlyReturn: true,
        phpunitCodeQuality: true,
        doctrineCodeQuality: true,
        symfonyCodeQuality: true,
    )
    ->withComposerBased(
        symfony: true,
        doctrine: true,
        phpunit: true,
    )
;
