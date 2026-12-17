<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Cron;

use Beehexa\McpServer\Model\Auth\TokenRepository;
use Beehexa\McpServer\Model\OAuth\AuthRequestRepository;
use Beehexa\McpServer\Model\OAuth\ClientRepository;
use Beehexa\McpServer\Model\OAuth\RefreshTokenRepository;

/**
 * Nightly OAuth housekeeping: unused dynamic clients (30 d), stale authorization requests, used or
 * expired refresh tokens (7 d), expired access tokens (1 d).
 */
class CleanOAuthClients
{
    public function __construct(
        private readonly ClientRepository $clients,
        private readonly AuthRequestRepository $requests,
        private readonly RefreshTokenRepository $refreshTokens,
        private readonly TokenRepository $tokens
    ) {
    }

    /**
     * @return int rows deleted
     */
    public function execute(): int
    {
        return $this->clients->deleteUnusedDcr() + $this->requests->deleteExpired()
            + $this->refreshTokens->deleteStale() + $this->tokens->deleteExpiredOAuth();
    }
}
