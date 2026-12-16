<?php
/**
 * Dev fixture: known stock levels for list_low_stock (needs Magento sample data, MSI on).
 *
 * Default source quantities (everything else in sample data stays at 100):
 *   24-WB02 0 (out of stock) · 24-WB03 1 · 24-WB04 2 · 24-WB05 3 · 24-WB06 7 with a -3 reservation (salable 4)
 *   24-WB07 5 · 24-WG01 6 · 24-WG02 7 · 24-WG03 8 · 24-UB02 9 · 24-UG01 10
 *   24-UG02 0 but the product is DISABLED · 24-UG03 1 but Manage Stock = No
 * Expected 10 lowest (enabled, managed): WB02 WB03 WB04 WB05 WB06 WB07 WG01 WG02 WG03 UB02.
 * Idempotent. Writes var/mcp-fixture-stock.json.
 *
 *   php dev-modules/magento-mcp-server/dev/fixtures/stock.php     (from the Magento root)
 */
declare(strict_types=1);

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Product\Action as ProductAction;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryApi\Api\Data\SourceItemInterfaceFactory;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;
use Magento\InventoryReservationsApi\Model\AppendReservationsInterface;
use Magento\InventoryReservationsApi\Model\ReservationBuilderInterface;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require getcwd() . '/app/bootstrap.php';

const QTY = [
    '24-WB02' => 0, '24-WB03' => 1, '24-WB04' => 2, '24-WB05' => 3, '24-WB06' => 7, '24-WB07' => 5,
    '24-WG01' => 6, '24-WG02' => 7, '24-WG03' => 8, '24-UB02' => 9, '24-UG01' => 10,
    '24-UG02' => 0, '24-UG03' => 1,
];
const RESERVED = ['24-WB06' => -3.0];
const DISABLED = '24-UG02';
const UNMANAGED = '24-UG03';
const EXPECTED_LOWEST_10 = [
    ['24-WB02', 0], ['24-WB03', 1], ['24-WB04', 2], ['24-WB05', 3], ['24-WB06', 4],
    ['24-WB07', 5], ['24-WG01', 6], ['24-WG02', 7], ['24-WG03', 8], ['24-UB02', 9],
];

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');

// Source quantities on the default source.
$items = [];
foreach (QTY as $sku => $qty) {
    $item = $om->get(SourceItemInterfaceFactory::class)->create();
    $item->setSku($sku);
    $item->setSourceCode('default');
    $item->setQuantity((float)$qty);
    $item->setStatus($qty > 0 ? SourceItemInterface::STATUS_IN_STOCK : SourceItemInterface::STATUS_OUT_OF_STOCK);
    $items[] = $item;
}
$om->get(SourceItemsSaveInterface::class)->execute($items);

// Reservations are append-only: append the difference to reach the target.
$db = $om->get(ResourceConnection::class)->getConnection();
$reservationTable = $om->get(ResourceConnection::class)->getTableName('inventory_reservation');
foreach (RESERVED as $sku => $target) {
    $current = (float)$db->fetchOne("SELECT COALESCE(SUM(quantity), 0) FROM $reservationTable WHERE sku = ? AND stock_id = 1", [$sku]);
    if (abs($target - $current) > 0.0001) {
        $reservation = $om->get(ReservationBuilderInterface::class)
            ->setStockId(1)->setSku($sku)->setQuantity($target - $current)
            ->setMetadata('{"event_type":"mcp_fixture","object_type":"fixture","object_id":"stock"}')
            ->build();
        $om->get(AppendReservationsInterface::class)->execute([$reservation]);
    }
}

// One disabled product, one product without stock management.
$repo = $om->get(ProductRepositoryInterface::class);
$om->get(ProductAction::class)->updateAttributes([(int)$repo->get(DISABLED)->getId()], ['status' => Status::STATUS_DISABLED], 0);
$registry = $om->get(StockRegistryInterface::class);
$stockItem = $registry->getStockItemBySku(UNMANAGED);
$stockItem->setUseConfigManageStock(false)->setManageStock(false);
$registry->updateStockItemBySku(UNMANAGED, $stockItem);

// Indexers run "on schedule" and cron is off on the dev stack: rebuild the stock indexes now.
foreach (['cataloginventory_stock', 'inventory'] as $indexerId) {
    $om->get(IndexerRegistry::class)->get($indexerId)->reindexAll();
}

$manifest = [
    'expected_lowest_10' => array_map(static fn (array $r): array => ['sku' => $r[0], 'salable_qty' => $r[1]], EXPECTED_LOWEST_10),
    'disabled' => DISABLED,
    'unmanaged' => UNMANAGED,
    'eleventh' => '24-UG01',
];
file_put_contents('var/mcp-fixture-stock.json', json_encode($manifest, JSON_PRETTY_PRINT) . "\n");
echo json_encode($manifest) . "\n";
