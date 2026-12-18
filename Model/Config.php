<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;

/**
 * Module settings. The endpoint is global (default scope only).
 */
class Config
{
    public const XML_PATH_ENABLED = 'beehexa_mcp/general/enabled';
    public const XML_PATH_EXPOSE_PII = 'beehexa_mcp/privacy/expose_pii';
    public const XML_PATH_DISABLED_TOOLS = 'beehexa_mcp/tools/disabled';
    public const XML_PATH_TOKEN_DEFAULT_EXPIRY_DAYS = 'beehexa_mcp/tokens/default_expiry_days';
    public const XML_PATH_REQUESTS_PER_MINUTE = 'beehexa_mcp/limits/requests_per_minute';
    public const XML_PATH_FAILED_AUTH_PER_MINUTE = 'beehexa_mcp/limits/failed_auth_per_minute';
    public const XML_PATH_MAX_SECONDS = 'beehexa_mcp/limits/max_seconds';
    public const XML_PATH_AUDIT_ENABLED = 'beehexa_mcp/audit/enabled';
    public const XML_PATH_AUDIT_RETENTION_DAYS = 'beehexa_mcp/audit/retention_days';
    public const XML_PATH_OAUTH_ENABLED = 'beehexa_mcp/oauth/enabled';
    public const XML_PATH_OAUTH_APPS = 'beehexa_mcp/oauth/apps';
    public const XML_PATH_OAUTH_ALLOW_OTHER_APPS = 'beehexa_mcp/oauth/allow_other_apps';
    public const XML_PATH_OAUTH_MAX_SCOPES = 'beehexa_mcp/oauth/max_scopes';
    public const XML_PATH_OAUTH_REFRESH_DAYS = 'beehexa_mcp/oauth/refresh_token_days';
    public const XML_PATH_NOTIFY_ADMIN_INBOX = 'beehexa_mcp/notifications/admin_inbox';
    public const XML_PATH_NOTIFY_EMAIL_ON_CONNECT = 'beehexa_mcp/notifications/email_on_connect';
    public const XML_PATH_NOTIFY_SECURITY_EMAIL = 'beehexa_mcp/notifications/security_email';

    public function __construct(private readonly ScopeConfigInterface $scopeConfig)
    {
    }

    public function isEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED);
    }

    /**
     * Admin opt-in to include customer contact data, addresses and order comments in tool output.
     */
    public function isPiiExposed(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_EXPOSE_PII);
    }

    /**
     * Tools switched off for every token.
     *
     * @return list<string>
     */
    public function getDisabledTools(): array
    {
        return $this->list(self::XML_PATH_DISABLED_TOOLS);
    }

    /** Expiry given to a new static token when none is chosen; 0 = never. */
    public function getDefaultTokenExpiryDays(): int
    {
        return max(0, (int)$this->scopeConfig->getValue(self::XML_PATH_TOKEN_DEFAULT_EXPIRY_DAYS));
    }

    /** Default per-token limit; 0 = unlimited. */
    public function getRequestsPerMinute(): int
    {
        return max(0, (int)$this->scopeConfig->getValue(self::XML_PATH_REQUESTS_PER_MINUTE));
    }

    /** Failed authentications per client IP and minute before answering 429; 0 = unlimited. */
    public function getFailedAuthPerMinute(): int
    {
        return max(0, (int)$this->scopeConfig->getValue(self::XML_PATH_FAILED_AUTH_PER_MINUTE));
    }

    /** Seconds one MCP request may take before PHP stops it; 0 = PHP's own max_execution_time. */
    public function getMaxSeconds(): int
    {
        return max(0, (int)$this->scopeConfig->getValue(self::XML_PATH_MAX_SECONDS));
    }

    public function isAuditEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_AUDIT_ENABLED);
    }

    /** Days to keep audit rows; 0 = keep forever. */
    public function getAuditRetentionDays(): int
    {
        return max(0, (int)$this->scopeConfig->getValue(self::XML_PATH_AUDIT_RETENTION_DAYS));
    }

    /** Connectors (OAuth) on, and the endpoint itself on. */
    public function isOAuthEnabled(): bool
    {
        return $this->isEnabled() && $this->scopeConfig->isSetFlag(self::XML_PATH_OAUTH_ENABLED);
    }

    /**
     * @return list<string> app codes (Model\Config\Source\OAuthApps) staff may connect
     */
    public function getOAuthApps(): array
    {
        return $this->list(self::XML_PATH_OAUTH_APPS);
    }

    public function isOtherOAuthAppsAllowed(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_OAUTH_ALLOW_OTHER_APPS);
    }

    /**
     * @return list<string> the most data scopes a connector may be granted
     */
    public function getOAuthMaxScopes(): array
    {
        return $this->list(self::XML_PATH_OAUTH_MAX_SCOPES);
    }

    public function getOAuthRefreshTokenDays(): int
    {
        return max(1, (int)$this->scopeConfig->getValue(self::XML_PATH_OAUTH_REFRESH_DAYS));
    }

    /** Admin Notification inbox entries for new connections and failed-login floods. */
    public function isAdminInboxEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_NOTIFY_ADMIN_INBOX);
    }

    /** E-mail the admin who just connected an AI app. */
    public function isEmailOnConnectEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_NOTIFY_EMAIL_ON_CONNECT);
    }

    /**
     * @return list<string> addresses that get every security notification (new connection, failed-login flood)
     */
    public function getSecurityEmails(): array
    {
        return array_values(array_filter($this->list(self::XML_PATH_NOTIFY_SECURITY_EMAIL), static fn (string $e): bool => filter_var($e, FILTER_VALIDATE_EMAIL) !== false));
    }

    /**
     * @return list<string>
     */
    private function list(string $path): array
    {
        $value = (string)$this->scopeConfig->getValue($path);

        return array_values(array_filter(array_map('trim', explode(',', $value)), 'strlen'));
    }
}
