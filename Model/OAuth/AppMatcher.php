<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\OAuth;

use Beehexa\McpServer\Model\Config;
use Beehexa\McpServer\Model\Config\Source\OAuthApps;

/**
 * Which known AI app a client belongs to, judged by its redirect URIs (and CIMD client id), and
 * whether the store lets that app ask staff for access. A client whose URIs point at several apps,
 * or at none, is "other".
 */
class AppMatcher
{
    public const OTHER = 'other';

    private const CLAUDE_CALLBACK = 'https://claude.ai/api/mcp/auth_callback';
    private const CHATGPT_CALLBACK = 'https://chatgpt.com/connector_platform_oauth_redirect';
    private const CHATGPT_CALLBACK_PREFIX = 'https://chatgpt.com/connector/oauth/';
    public const CLAUDE_CODE_CIMD = 'https://claude.ai/oauth/claude-code-client-metadata';

    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @param list<string> $redirectUris
     */
    public function appFor(array $redirectUris, ?string $clientId = null): string
    {
        if ($clientId === self::CLAUDE_CODE_CIMD) {
            return OAuthApps::CLAUDE_CODE;
        }
        $apps = [];
        foreach ($redirectUris as $uri) {
            $apps[self::appOfUri($uri)] = true;
        }

        return count($apps) === 1 ? (string)array_key_first($apps) : self::OTHER;
    }

    public function isAllowed(string $app): bool
    {
        if ($app === self::OTHER) {
            return $this->config->isOtherOAuthAppsAllowed();
        }

        return in_array($app, $this->config->getOAuthApps(), true);
    }

    public static function isLoopback(string $uri): bool
    {
        $parts = parse_url($uri);

        return is_array($parts) && ($parts['scheme'] ?? '') === 'http'
            && in_array($parts['host'] ?? '', ['localhost', '127.0.0.1', '[::1]'], true);
    }

    /** The URI with its port removed (for loopback comparison). */
    public static function withoutPort(string $uri): string
    {
        return (string)preg_replace('~^(https?://(?:\[[^\]]+\]|[^/:]+)):\d+~', '$1', $uri);
    }

    private static function appOfUri(string $uri): string
    {
        if ($uri === self::CLAUDE_CALLBACK) {
            return OAuthApps::CLAUDE;
        }
        if ($uri === self::CHATGPT_CALLBACK || (str_starts_with($uri, self::CHATGPT_CALLBACK_PREFIX)
                && preg_match('~^[A-Za-z0-9_-]+$~', substr($uri, strlen(self::CHATGPT_CALLBACK_PREFIX))))) {
            return OAuthApps::CHATGPT;
        }
        if (self::isLoopback($uri)) {
            return OAuthApps::CLAUDE_CODE;
        }

        return self::OTHER;
    }
}
