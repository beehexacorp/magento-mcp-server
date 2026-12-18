<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Block\Adminhtml\Config;

use Beehexa\McpServer\Model\Auth\IssuedTokenHolder;
use Beehexa\McpServer\Model\Auth\Token;
use Beehexa\McpServer\Model\Auth\TokenOptions;
use Beehexa\McpServer\Model\Auth\TokenRepository;
use Beehexa\McpServer\Model\Auth\TokenRequestReader;
use Beehexa\McpServer\Model\Auth\TokenRestrictions;
use Beehexa\McpServer\Model\Config;
use Beehexa\McpServer\Model\Config\Source\Tools as ToolsSource;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\UrlInterface;

/**
 * Status, endpoint URL(s) and token controls on HexaSync > MCP Server.
 */
class Endpoint extends Template
{
    public const ROUTE_PATH = 'beehexa-mcp';

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly Config $config,
        private readonly TokenRepository $tokenRepository,
        private readonly IssuedTokenHolder $issuedTokenHolder,
        private readonly TokenRestrictions $restrictions,
        private readonly ToolsSource $toolsSource,
        private readonly TokenOptions $tokenOptions,
        private readonly TokenRequestReader $requestReader,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function isEnabled(): bool
    {
        return $this->config->isEnabled();
    }

    public function hasActiveToken(): bool
    {
        return $this->tokenRepository->hasActiveToken();
    }

    /**
     * @return list<Token>
     */
    public function getTokens(): array
    {
        return $this->tokenRepository->getList();
    }

    /**
     * @return 'active'|'revoked'|'expired'
     */
    public function getStatus(Token $token): string
    {
        return $token->status(time());
    }

    /**
     * @return list<int>
     */
    public function getExpiryChoices(): array
    {
        return $this->requestReader->expiryChoices();
    }

    /** 0 = never */
    public function getDefaultExpiryDays(): int
    {
        return $this->requestReader->defaultExpiryDays();
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function getToolOptions(): array
    {
        return $this->toolsSource->toOptionArray();
    }

    /**
     * @return array<string, string> website code => name
     */
    public function getWebsiteOptions(): array
    {
        return $this->tokenOptions->websiteOptions();
    }

    /** UTC datetime from the token table → admin locale and timezone. */
    public function formatUtc(?string $utc): string
    {
        if ($utc === null) {
            return '';
        }

        return $this->_localeDate->formatDateTime(
            new \DateTime($utc, new \DateTimeZone('UTC')),
            \IntlDateFormatter::MEDIUM,
            \IntlDateFormatter::SHORT
        );
    }

    /**
     * Human summary of a token's restrictions.
     *
     * @return list<string>
     */
    public function getRestrictions(Token $token): array
    {
        return $this->restrictions->describe($token);
    }

    /** Raw token, only right after generation in this same request. */
    public function getIssuedToken(): ?string
    {
        return $this->issuedTokenHolder->get();
    }

    /**
     * One URL per distinct store-view base link URL (a store code is included when web/url/use_store is on).
     *
     * @return array<string, string> url => store view names
     */
    public function getEndpointUrls(): array
    {
        $urls = [];
        foreach ($this->_storeManager->getStores() as $store) {
            $url = rtrim((string)$store->getBaseUrl(UrlInterface::URL_TYPE_LINK, true), '/') . '/' . self::ROUTE_PATH;
            $urls[$url][] = (string)$store->getName();
        }

        return array_map(static fn (array $names): string => implode(', ', $names), $urls);
    }

    public function getPrimaryEndpointUrl(): string
    {
        return (string)(array_key_first($this->getEndpointUrls()) ?? '');
    }

    public function getCreateUrl(): string
    {
        return $this->getUrl('beehexa_mcp/token/create');
    }

    public function getRevokeUrl(): string
    {
        return $this->getUrl('beehexa_mcp/token/revoke');
    }

    public function isOAuthEnabled(): bool
    {
        return $this->config->isOAuthEnabled();
    }

    public function getCheckConnectorsUrl(): string
    {
        return $this->getUrl('beehexa_mcp/oauth/check');
    }

    public function getConnectionsUrl(): string
    {
        return $this->getUrl('beehexa_mcp/connections/index');
    }

    public function getConnectorsConfigUrl(): string
    {
        return $this->getUrl('adminhtml/system_config/edit', ['section' => 'beehexa_mcp']) . '#beehexa_mcp_oauth-link';
    }

    public function getConfigUrl(): string
    {
        return $this->getUrl('adminhtml/system_config/edit', ['section' => 'beehexa_mcp']);
    }
}
