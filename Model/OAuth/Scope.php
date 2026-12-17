<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\OAuth;

/**
 * The OAuth scopes this server understands (phase A: read-only). Each data scope maps to exactly one
 * Magento ACL "view" resource: an admin can only grant a connector what their own role allows.
 */
final class Scope
{
    public const CATALOG_READ = 'catalog:read';
    public const INVENTORY_READ = 'inventory:read';
    public const ORDERS_READ = 'orders:read';
    public const INVOICES_READ = 'invoices:read';
    public const SHIPMENTS_READ = 'shipments:read';
    public const CREDITMEMOS_READ = 'creditmemos:read';
    public const CUSTOMERS_PII = 'customers:pii';
    /** Asks for a refresh token (claude.ai only requests one when this is advertised). */
    public const OFFLINE_ACCESS = 'offline_access';

    /** scope => [label, Magento ACL resource required to grant it, tools it unlocks] */
    private const DEFINITIONS = [
        self::CATALOG_READ => ['Read products', 'Magento_Catalog::products', ['find_product']],
        self::INVENTORY_READ => ['Read stock levels', 'Magento_Catalog::products', ['get_inventory', 'list_low_stock']],
        self::ORDERS_READ => ['Read orders', 'Magento_Sales::actions_view', ['get_order', 'list_orders']],
        self::INVOICES_READ => ['Read invoices', 'Magento_Sales::sales_invoice', ['get_invoice', 'list_invoices']],
        self::SHIPMENTS_READ => ['Read shipments and tracking', 'Magento_Sales::shipment', ['get_shipment', 'list_shipments']],
        self::CREDITMEMOS_READ => ['Read credit memos (refunds)', 'Magento_Sales::sales_creditmemo', ['get_creditmemo', 'list_creditmemos']],
        self::CUSTOMERS_PII => ['See customer names, e-mails, phones and addresses', 'Magento_Customer::manage', []],
        self::OFFLINE_ACCESS => ['Stay connected (refresh token)', null, []],
    ];

    /**
     * @return list<string> every scope, in display order
     */
    public static function all(): array
    {
        return array_keys(self::DEFINITIONS);
    }

    /**
     * @return list<string> scopes that unlock data (everything but offline_access)
     */
    public static function data(): array
    {
        return array_values(array_filter(self::all(), static fn (string $s): bool => $s !== self::OFFLINE_ACCESS));
    }

    public static function isKnown(string $scope): bool
    {
        return isset(self::DEFINITIONS[$scope]);
    }

    public static function label(string $scope): string
    {
        return self::DEFINITIONS[$scope][0] ?? $scope;
    }

    /** Magento ACL resource an admin needs to grant the scope; null = none. */
    public static function aclResource(string $scope): ?string
    {
        return self::DEFINITIONS[$scope][1] ?? null;
    }

    /**
     * @return list<string> tool names the scope unlocks
     */
    public static function tools(string $scope): array
    {
        return self::DEFINITIONS[$scope][2] ?? [];
    }

    /** The scope a tool needs, or null for tools without one (none today). */
    public static function forTool(string $tool): ?string
    {
        foreach (self::DEFINITIONS as $scope => [, , $tools]) {
            if (in_array($tool, $tools, true)) {
                return $scope;
            }
        }

        return null;
    }

    /**
     * Parses a space-separated scope string; unknown scopes are returned separately.
     *
     * @return array{0: list<string>, 1: list<string>} known, unknown
     */
    public static function parse(string $scopeParam): array
    {
        $known = $unknown = [];
        foreach (array_unique(preg_split('/\s+/', trim($scopeParam), -1, PREG_SPLIT_NO_EMPTY) ?: []) as $scope) {
            if (self::isKnown($scope)) {
                $known[] = $scope;
            } else {
                $unknown[] = $scope;
            }
        }

        return [$known, $unknown];
    }
}
