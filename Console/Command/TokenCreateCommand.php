<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Console\Command;

use Beehexa\McpServer\Model\Auth\TokenOptions;
use Beehexa\McpServer\Model\Auth\TokenRepository;
use Magento\Framework\Console\Cli;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento beehexa:mcp:token:create <name> [--expires-days=N] [--tools=a,b] [--websites=base,b2b] [--allow-pii] [--rate-limit=N]
 *
 * Prints the raw token once.
 */
class TokenCreateCommand extends Command
{
    public function __construct(
        private readonly TokenRepository $tokenRepository,
        private readonly TokenOptions $options
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('beehexa:mcp:token:create')
            ->setDescription('Create a read-only Bearer token for the Beehexa MCP endpoint (shown once).')
            ->addArgument('name', InputArgument::REQUIRED, 'Label, e.g. "Claude Code - Jane"')
            ->addOption('expires-days', null, InputOption::VALUE_REQUIRED, 'Expire after N days (default: never)')
            ->addOption('tools', null, InputOption::VALUE_REQUIRED, 'Comma-separated tool names this token may use (default: all)')
            ->addOption('websites', null, InputOption::VALUE_REQUIRED, 'Comma-separated website codes this token may read (default: all)')
            ->addOption('allow-pii', null, InputOption::VALUE_NONE, 'May see customer personal data (only while "Expose Customer Personal Data" is on)')
            ->addOption('rate-limit', null, InputOption::VALUE_REQUIRED, 'Requests per minute for this token (default: the configured limit)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            [$token, $raw] = $this->tokenRepository->create(...$this->createArguments($input));
        } catch (LocalizedException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Cli::RETURN_FAILURE;
        }

        $output->writeln(sprintf('<info>Token #%d "%s" created. Shown only once, store it now:</info>', $token->id, $token->name));
        $output->writeln($raw);

        return Cli::RETURN_SUCCESS;
    }

    /**
     * @return array<string, mixed> named arguments for TokenRepository::create()
     * @throws LocalizedException
     */
    private function createArguments(InputInterface $input): array
    {
        $expires = $input->getOption('expires-days');
        if ($expires !== null && !ctype_digit((string)$expires)) {
            throw new LocalizedException(__('--expires-days must be a whole number of days.'));
        }

        return [
            'name' => (string)$input->getArgument('name'),
            'expiresInDays' => $expires === null ? null : (int)$expires,
            'allowedTools' => $this->options->tools($input->getOption('tools')),
            'allowedWebsites' => $this->options->websites($input->getOption('websites')),
            'allowPii' => (bool)$input->getOption('allow-pii'),
            'rateLimit' => $this->options->rateLimit($input->getOption('rate-limit')),
        ];
    }
}
