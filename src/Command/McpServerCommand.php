<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Command;

use DH\Auditor\Mcp\AuditorMcpServer;
use DH\Auditor\Mcp\Tool\AuditTools;
use DH\AuditorBundle\Tests\Command\McpServerCommandTest;
use Mcp\Server\Transport\StdioTransport;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Runs the read-only MCP server of the audit log over stdio, for an MCP client that starts it as a process.
 *
 * The server reads as the user given by --user, loaded through the user providers of the security configuration:
 * the "view" roles of the entities and the read scope see that user. Without --user, only the entities without
 * "view" roles can be read.
 *
 * Standard output carries the MCP messages only: messages for humans go to the error output.
 *
 * @see McpServerCommandTest
 */
#[AsCommand(name: 'audit:mcp', description: 'Runs the read-only MCP server of the audit log over stdio')]
final class McpServerCommand extends Command
{
    public const string FIREWALL = 'dh_auditor_mcp';

    /**
     * @var resource
     */
    private $input = STDIN;

    /**
     * @var resource
     */
    private $output = STDOUT;

    /**
     * @param ?UserProviderInterface<UserInterface> $userProvider
     */
    public function __construct(
        private readonly AuditTools $tools,
        private readonly ?UserProviderInterface $userProvider = null,
        private readonly ?TokenStorageInterface $tokenStorage = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        parent::__construct();
    }

    /**
     * Streams of the MCP messages (standard input and output by default).
     *
     * @param resource $input
     * @param resource $output
     *
     * @internal for the tests
     */
    public function setStreams($input, $output): void
    {
        $this->input = $input;
        $this->output = $output;
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addOption('user', 'u', InputOption::VALUE_REQUIRED, 'Identifier of the user the server reads as (loaded through the security user providers)')
            ->setHelp(<<<'HELP'
                The <info>%command.name%</info> command runs a read-only MCP (Model Context Protocol) server of the audit
                log over stdio. Configure your MCP client to start it:

                  <info>{"command": "php", "args": ["bin/console", "audit:mcp", "--user=support@example.com"]}</info>

                The server reads as the given user: the "view" roles of the audited entities and the read scope apply.
                HELP)
        ;
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        $identifier = $input->getOption('user');
        if (\is_string($identifier) && '' !== $identifier) {
            if (!$this->userProvider instanceof UserProviderInterface || !$this->tokenStorage instanceof TokenStorageInterface) {
                $errors->writeln('<error>The --user option needs symfony/security-bundle with a user provider.</error>');

                return Command::FAILURE;
            }

            try {
                $user = $this->userProvider->loadUserByIdentifier($identifier);
            } catch (UserNotFoundException) {
                $errors->writeln(\sprintf('<error>User "%s" not found.</error>', $identifier));

                return Command::FAILURE;
            }

            $this->tokenStorage->setToken(new UsernamePasswordToken($user, self::FIREWALL, $user->getRoles()));
            $errors->writeln(\sprintf('auditor MCP server: reading as "%s".', $user->getUserIdentifier()), OutputInterface::VERBOSITY_VERBOSE);
        } else {
            $errors->writeln('auditor MCP server: no --user, only the entities without "view" roles can be read.', OutputInterface::VERBOSITY_VERBOSE);
        }

        try {
            $builder = AuditorMcpServer::builder($this->tools);
            if ($this->logger instanceof LoggerInterface) {
                $builder->setLogger($this->logger);
            }

            $builder->build()->run(new StdioTransport($this->input, $this->output, $this->logger));
        } finally {
            $this->tokenStorage?->setToken(null);
        }

        return Command::SUCCESS;
    }
}
