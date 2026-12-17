<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Cron;

use Beehexa\McpServer\Model\OAuth\ClientRepository;

/**
 * Removes dynamically registered OAuth clients that were never used or not used for a month.
 */
class CleanOAuthClients
{
    public function __construct(private readonly ClientRepository $clients)
    {
    }

    public function execute(): int
    {
        return $this->clients->deleteUnusedDcr();
    }
}
