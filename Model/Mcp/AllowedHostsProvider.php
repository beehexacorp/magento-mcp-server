<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Mcp;

use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Host names the MCP endpoint answers on: the host of every store view's base URL
 * (secure and unsecure, link and web). Passed to the SDK's DNS-rebinding middleware,
 * whose default (localhost only) would 403 a real store domain.
 */
class AllowedHostsProvider
{
    /** @var list<string>|null */
    private ?array $hosts = null;

    public function __construct(private readonly StoreManagerInterface $storeManager)
    {
    }

    /**
     * @return list<string> lowercase host names without port; IPv6 literals bracketed
     */
    public function hosts(): array
    {
        if ($this->hosts !== null) {
            return $this->hosts;
        }

        $hosts = [];
        foreach ($this->storeManager->getStores(true) as $store) {
            foreach ([UrlInterface::URL_TYPE_LINK, UrlInterface::URL_TYPE_WEB] as $type) {
                foreach ([false, true] as $secure) {
                    $host = $this->hostOf((string)$store->getBaseUrl($type, $secure));
                    if ($host !== null) {
                        $hosts[$host] = true;
                    }
                }
            }
        }

        return $this->hosts = array_keys($hosts);
    }

    public function isAllowed(string $hostHeader): bool
    {
        $host = $this->hostOf('http://' . trim($hostHeader));

        return $host !== null && in_array($host, $this->hosts(), true);
    }

    private function hostOf(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }
        $host = strtolower($host);
        // parse_url keeps IPv6 brackets; the SDK compares bracketed literals too.
        return $host;
    }
}
