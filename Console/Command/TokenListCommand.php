<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Console\Command;

use Beehexa\McpServer\Model\Auth\TokenRepository;
use Beehexa\McpServer\Model\Auth\TokenRestrictions;
use Magento\Framework\Console\Cli;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento beehexa:mcp:token:list — never shows secrets (only the last characters).
 */
class TokenListCommand extends Command
{
    public function __construct(
        private readonly TokenRepository $tokenRepository,
        private readonly TokenRestrictions $restrictions
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('beehexa:mcp:token:list')
            ->setDescription('List Beehexa MCP tokens (dates in UTC).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $now = time();
        $table = new Table($output);
        $table->setHeaders(['ID', 'Name', 'Token', 'Status', 'Restrictions', 'Created', 'Expires', 'Last used']);
        foreach ($this->tokenRepository->getList() as $token) {
            $table->addRow([
                $token->id,
                $token->name,
                'bhxmcp_…' . $token->hint,
                $token->status($now),
                implode('; ', $this->restrictions->describe($token)) ?: '-',
                $token->createdAt,
                $token->expiresAt ?? 'never',
                $token->lastUsedAt ?? 'never',
            ]);
        }
        $table->render();

        return Cli::RETURN_SUCCESS;
    }
}
