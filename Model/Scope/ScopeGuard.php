<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Scope;

use Beehexa\McpServer\Model\Auth\RequestContext;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use Mcp\Server\Exception\ToolCallException;

/**
 * The websites (and so store views) the current token may read. A token without a website list
 * sees everything. Codes outside the scope are treated exactly like codes that do not exist, so
 * an agent cannot even learn they are there.
 */
class ScopeGuard
{
    public function __construct(
        private readonly RequestContext $requestContext,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /** No token in context (never the case on the endpoint) counts as restricted to nothing. */
    public function isRestricted(): bool
    {
        $token = $this->requestContext->getToken();

        return $token === null || $token->allowedWebsites !== null;
    }

    /**
     * Websites in scope (admin website excluded), keyed by id.
     *
     * @return array<int, WebsiteInterface>
     */
    public function websites(): array
    {
        $token = $this->requestContext->getToken();
        $allowed = $token === null ? [] : $token->allowedWebsites;
        $out = [];
        foreach ($this->storeManager->getWebsites() as $website) {
            if ($allowed === null || in_array((string)$website->getCode(), $allowed, true)) {
                $out[(int)$website->getId()] = $website;
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * @return list<string>
     */
    public function websiteCodes(): array
    {
        return array_values(array_map(static fn (WebsiteInterface $w): string => (string)$w->getCode(), $this->websites()));
    }

    /**
     * @return list<int>
     */
    public function websiteIds(): array
    {
        return array_keys($this->websites());
    }

    /**
     * Store views in scope (admin store excluded), keyed by id.
     *
     * @return array<int, StoreInterface>
     */
    public function stores(): array
    {
        $websiteIds = array_flip($this->websiteIds());
        $out = [];
        foreach ($this->storeManager->getStores() as $store) {
            if (isset($websiteIds[(int)$store->getWebsiteId()])) {
                $out[(int)$store->getId()] = $store;
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * Store view ids to filter on, or null when the token is not restricted.
     *
     * @return list<int>|null
     */
    public function storeIdsFilter(): ?array
    {
        return $this->isRestricted() ? array_keys($this->stores()) : null;
    }

    public function isStoreAllowed(int $storeId): bool
    {
        return !$this->isRestricted() || isset($this->stores()[$storeId]);
    }

    /**
     * @throws ToolCallException for an unknown or out-of-scope store view code
     */
    public function storeIdByCode(string $code): int
    {
        foreach ($this->stores() as $id => $store) {
            if ($store->getCode() === $code) {
                return $id;
            }
        }
        $known = array_values(array_map(static fn (StoreInterface $s): string => (string)$s->getCode(), $this->stores()));

        throw new ToolCallException(sprintf('Unknown store view code "%s". Known: %s.', $code, implode(', ', $known) ?: 'none'));
    }

    /**
     * @throws ToolCallException for an unknown or out-of-scope website code
     */
    public function assertWebsiteCode(string $code): void
    {
        $known = $this->websiteCodes();
        if (!in_array($code, $known, true)) {
            throw new ToolCallException(sprintf('Unknown website code "%s". Known: %s.', $code, implode(', ', $known) ?: 'none'));
        }
    }

    /**
     * Store view whose timezone answers date questions: the default store view, or for a
     * restricted token the default store view of its first website.
     */
    public function defaultStoreId(): int
    {
        if (!$this->isRestricted()) {
            return (int)$this->storeManager->getDefaultStoreView()?->getId();
        }
        foreach ($this->websites() as $website) {
            $store = $this->storeManager->getGroup($website->getDefaultGroupId())->getDefaultStoreId();
            if ($store) {
                return (int)$store;
            }
        }

        return (int)array_key_first($this->stores());
    }

    /**
     * Makes the current store view one the token may read.
     *
     * Store-scoped values (product name, status, website price…) come from the current store, which
     * Magento resolves from the request URL. A token limited to website B calling website A's URL
     * would otherwise read A's values for B's products. Switch to the token's default store view.
     */
    public function alignCurrentStore(): void
    {
        if (!$this->isRestricted()) {
            return;
        }
        $current = (int)$this->storeManager->getStore()->getId();
        if (!isset($this->stores()[$current])) {
            $target = $this->defaultStoreId();
            // No store view in scope at all: the admin store (values without store overrides).
            $this->storeManager->setCurrentStore($target > 0 ? $target : 0);
        }
    }

    public function isProductInScope(ProductInterface $product): bool
    {
        if (!$this->isRestricted()) {
            return true;
        }
        $ids = method_exists($product, 'getWebsiteIds') ? array_map('intval', (array)$product->getWebsiteIds()) : [];

        return array_intersect($ids, $this->websiteIds()) !== [];
    }
}
