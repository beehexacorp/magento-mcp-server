<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Console\Command;

use Beehexa\McpServer\Model\Auth\TokenRepository;
use Magento\Framework\Console\Cli;
use Magento\Framework\Exception\NoSuchEntityException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento beehexa:mcp:token:revoke <id> — the token stops working immediately.
 */
class TokenRevokeCommand extends Command
{
    public function __construct(private readonly TokenRepository $tokenRepository)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('beehexa:mcp:token:revoke')
            ->setDescription('Revoke a Beehexa MCP token (it stops working immediately).')
            ->addArgument('id', InputArgument::REQUIRED, 'Token ID (see beehexa:mcp:token:list)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = (int)$input->getArgument('id');
        try {
            $revoked = $this->tokenRepository->revoke($id);
        } catch (NoSuchEntityException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Cli::RETURN_FAILURE;
        }
        $output->writeln($revoked ? "<info>Token #$id revoked.</info>" : "Token #$id was already revoked.");

        return Cli::RETURN_SUCCESS;
    }
}
