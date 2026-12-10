<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Console\Command;

use Beehexa\McpServer\Model\Auth\TokenManager;
use Magento\Framework\Console\Cli;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento beehexa:mcp:token:generate [--regenerate]
 *
 * Prints the new raw token once. Regenerating invalidates the previous token.
 */
class GenerateTokenCommand extends Command
{
    private const OPTION_REGENERATE = 'regenerate';

    public function __construct(private readonly TokenManager $tokenManager)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('beehexa:mcp:token:generate')
            ->setDescription('Generate the read-only Bearer token for the Beehexa MCP endpoint (shown once).')
            ->addOption(
                self::OPTION_REGENERATE,
                null,
                InputOption::VALUE_NONE,
                'Replace the existing token; the old one stops working immediately.'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($this->tokenManager->hasToken() && !$input->getOption(self::OPTION_REGENERATE)) {
            $output->writeln('<error>A token already exists. Use --regenerate to replace it (the old token stops working).</error>');

            return Cli::RETURN_FAILURE;
        }

        $token = $this->tokenManager->generate();
        $output->writeln('<info>New MCP token (shown only once, store it now):</info>');
        $output->writeln($token);

        return Cli::RETURN_SUCCESS;
    }
}
