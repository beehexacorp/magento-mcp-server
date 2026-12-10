<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Block\Adminhtml\Config;

use Beehexa\McpServer\Model\Auth\IssuedTokenHolder;
use Beehexa\McpServer\Model\Auth\TokenManager;
use Beehexa\McpServer\Model\Config;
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
        private readonly TokenManager $tokenManager,
        private readonly IssuedTokenHolder $issuedTokenHolder,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function isEnabled(): bool
    {
        return $this->config->isEnabled();
    }

    public function hasToken(): bool
    {
        return $this->tokenManager->hasToken();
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

    public function getRegenerateUrl(): string
    {
        return $this->getUrl('beehexa_mcp/token/regenerate');
    }

    public function getConfigUrl(): string
    {
        return $this->getUrl('adminhtml/system_config/edit', ['section' => 'beehexa_mcp']);
    }
}
