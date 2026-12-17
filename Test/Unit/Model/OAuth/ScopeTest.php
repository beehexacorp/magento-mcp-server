<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\OAuth;

use Beehexa\McpServer\Model\OAuth\Scope;
use PHPUnit\Framework\TestCase;

class ScopeTest extends TestCase
{
    public function testEveryDataScopeMapsToOneAclResourceAndToolsAreUnique(): void
    {
        $seen = [];
        foreach (Scope::data() as $scope) {
            $this->assertNotNull(Scope::aclResource($scope), $scope);
            foreach (Scope::tools($scope) as $tool) {
                $this->assertArrayNotHasKey($tool, $seen, "$tool in two scopes");
                $seen[$tool] = $scope;
                $this->assertSame($scope, Scope::forTool($tool));
            }
        }
        $this->assertNull(Scope::aclResource(Scope::OFFLINE_ACCESS));
        $this->assertNull(Scope::forTool('nope'));
    }

    public function testEveryToolOfTheModuleHasAScope(): void
    {
        $tools = ['find_product', 'get_inventory', 'list_low_stock', 'get_order', 'list_orders', 'get_invoice', 'list_invoices',
            'get_shipment', 'list_shipments', 'get_creditmemo', 'list_creditmemos'];
        foreach ($tools as $tool) {
            $this->assertNotNull(Scope::forTool($tool), $tool);
        }
    }

    public function testParseSplitsAndSortsUnknown(): void
    {
        $this->assertSame(
            [['orders:read', 'offline_access'], ['orders:write', 'x']],
            Scope::parse("  orders:read orders:write\torders:read offline_access x ")
        );
        $this->assertSame([[], []], Scope::parse(''));
    }
}
