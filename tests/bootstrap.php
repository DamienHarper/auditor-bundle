<?php

declare(strict_types=1);

use Symfony\AI\Agent\Toolbox\Event\ToolCallsRequested;

if (isset($_ENV['BOOTSTRAP_CLEAR_CACHE_ENV'])) {
    // executes the "php bin/console cache:clear" command of each environment (comma-separated)
    foreach (explode(',', $_ENV['BOOTSTRAP_CLEAR_CACHE_ENV']) as $environment) {
        passthru(sprintf(
            'APP_ENV=%s php "%s/App/bin/console" cache:clear --no-warmup --quiet',
            escapeshellarg(mb_trim($environment)),
            __DIR__
        ));
    }
}

require __DIR__.'/App/config/bootstrap.php';

// an event of symfony/ai-agent released after 1.0.0-BETA1
if (!class_exists(ToolCallsRequested::class)) {
    require __DIR__.'/Fixtures/Agent/ToolCallsRequested.php';
}
