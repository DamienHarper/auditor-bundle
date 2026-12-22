<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Command;

use DH\AuditorBundle\Viewer\ActivityGraphProvider;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'audit:cache:clear',
    description: 'Clear the cache of the audit viewer',
    help: <<<'HELP'
        The <info>%command.name%</info> command clears the cache of the audit viewer: its
        activity graph, its action counts and its filter lists.

        Clear the whole cache:
            <info>php %command.full_name%</info>

        Clear cache for a specific entity:
            <info>php %command.full_name% --entity="App\Entity\User"</info>

        Note: Clearing all cache requires a cache pool that supports tags (TagAwareAdapterInterface).
        If your cache pool doesn't support tags, you can only clear cache for specific entities.
        HELP,
)]
final class ClearActivityCacheCommand extends Command
{
    public function __construct(
        private readonly ?ActivityGraphProvider $activityGraphProvider = null,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addOption('entity', null, InputOption::VALUE_REQUIRED, 'Clear cache for a specific entity (FQCN)')
        ;
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->activityGraphProvider instanceof ActivityGraphProvider) {
            $io->warning('The viewer cache is not configured.');

            return Command::SUCCESS;
        }

        if (!$this->activityGraphProvider->isCacheAvailable()) {
            $io->warning([
                'The viewer cache is not available.',
                'Make sure it is enabled in configuration ("viewer.cache").',
            ]);

            return Command::SUCCESS;
        }

        /** @var null|string $entity */
        $entity = $input->getOption('entity');

        if ($this->activityGraphProvider->clearCache($entity)) {
            $message = null !== $entity
                ? \sprintf('Cache cleared for entity: %s', $entity)
                : 'All viewer cache cleared.';
            $io->success($message);
        } elseif (null === $entity) {
            $io->warning([
                'Could not clear all cache.',
                'Your cache pool may not support tags (TagAwareCacheInterface).',
                'Try clearing cache for a specific entity with --entity option.',
            ]);
        } else {
            $io->warning(\sprintf('Could not clear cache for entity: %s', $entity));
        }

        return Command::SUCCESS;
    }
}
