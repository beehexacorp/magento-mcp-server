<?php
/**
 * Dev fixture: known orders for the order tools' tests (needs Magento sample data).
 *
 * Creates (once) a second store view `mcp_second` and six guest orders placed through the real
 * quote → order flow, then (on every run) re-dates them relative to "now" in the store timezone
 * and writes a manifest to var/mcp-fixture-orders.json. Invoices, shipments and credit memos are re-dated
 * to their order's created_at (manifest: "documents" per order).
 *
 *   today_0030      pending     today 00:30 store-local (previous UTC day in UTC+ timezones)
 *   yesterday_2330  processing  yesterday 23:30 store-local (invoiced, then PARTIALLY refunded: credit memo
 *                               of 1 unit, adjustment fee 0 — order stays processing)
 *   days10          complete    10 days ago (invoiced + shipped; shipment has tracking FIX-TRACK-10 / custom carrier)
 *   days40          canceled    40 days ago
 *   days120         pending     120 days ago (outside the 90-day window)
 *   second_dup      pending     store mcp_second, 2 days ago, SAME increment_id as today_0030
 *
 * Run inside the php container from the Magento root (requires system/smtp/disable=1 — no mail):
 *   php dev-modules/magento-mcp-server/dev/fixtures/orders.php
 */
declare(strict_types=1);

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DataObject;
use Magento\Framework\DB\Transaction;
use Magento\Framework\Event\Observer as EventObserver;
use Magento\SalesSequence\Observer\SequenceCreatorObserver;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\QuoteFactory;
use Magento\Quote\Model\QuoteManagement;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Convert\Order as OrderConverter;
use Magento\Sales\Model\Order\CreditmemoFactory;
use Magento\Sales\Api\ShipmentRepositoryInterface;
use Magento\Sales\Api\ShipmentTrackRepositoryInterface;
use Magento\Sales\Model\Order\Shipment\TrackFactory;
use Magento\Sales\Model\Service\CreditmemoService;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Service\InvoiceService;
use Magento\Store\Model\ResourceModel\Store as StoreResource;
use Magento\Store\Model\StoreFactory;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require getcwd() . '/app/bootstrap.php';

const EMAIL_DOMAIN = '@mcp-fixture.example.test';
const SECOND_STORE = 'mcp_second';
const MANIFEST = 'var/mcp-fixture-orders.json';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('frontend');

$config = $om->get(ScopeConfigInterface::class);
if (!$config->isSetFlag('system/smtp/disable')) {
    fwrite(STDERR, "Refusing to place orders while e-mail is enabled. Run: bin/magento config:set system/smtp/disable 1\n");
    exit(1);
}

$storeManager = $om->get(StoreManagerInterface::class);
$db = $om->get(ResourceConnection::class)->getConnection();
$orderTable = $om->get(ResourceConnection::class)->getTableName('sales_order');
$gridTable = $om->get(ResourceConnection::class)->getTableName('sales_order_grid');

// --- second store view ----------------------------------------------------------------------
$sequenceTable = static fn (int $storeId): string => $om->get(ResourceConnection::class)->getTableName('sequence_order_' . $storeId);
$second = $om->get(StoreFactory::class)->create()->load(SECOND_STORE, 'code');
if (!$second->getId()) {
    $default = $storeManager->getStore('default');
    $second->setCode(SECOND_STORE)->setName('MCP Second Store View')
        ->setWebsiteId($default->getWebsiteId())->setGroupId($default->getStoreGroupId())
        ->setIsActive(1)->setSortOrder(10);
    $om->get(StoreResource::class)->save($second);
    $storeManager->reinitStores();
    $second = $om->get(StoreFactory::class)->create()->load(SECOND_STORE, 'code');
}
// Sales sequences for the new store. Not via the `store_add` event: its CatalogSearch observer
// pings the search engine, which this dev stack does not run.
if (!$db->isTableExists($sequenceTable((int)$second->getId()))) {
    $om->get(SequenceCreatorObserver::class)->execute(new EventObserver(['store' => $second]));
}

// --- orders ------------------------------------------------------------------------------------
$plan = [
    // key => [store code, sku, final status, days ago, local time]
    'today_0030' => ['default', '24-UG06', 'pending', 0, '00:30:00'],
    'yesterday_2330' => ['default', '24-UG07', 'processing', 1, '23:30:00'],
    'days10' => ['default', '24-WB01', 'complete', 10, '12:00:00'],
    'days40' => ['default', '24-UG06', 'canceled', 40, '12:00:00'],
    'days120' => ['default', '24-UG07', 'pending', 120, '12:00:00'],
    'second_dup' => [SECOND_STORE, '24-WB01', 'pending', 2, '12:00:00'],
];

$orderRepository = $om->get(OrderRepositoryInterface::class);
$placeOrder = static function (string $key, string $storeCode, string $sku) use ($om, $storeManager): Order {
    $store = $storeManager->getStore($storeCode);
    $storeManager->setCurrentStore($store->getId());

    $quote = $om->get(QuoteFactory::class)->create();
    $quote->setStore($store)->setCurrency();
    $quote->setCustomerIsGuest(true)
        ->setCustomerEmail($key . EMAIL_DOMAIN)
        ->setCustomerFirstname('Fixture')
        ->setCustomerLastname(ucfirst(str_replace('_', '', $key)));

    $product = $om->get(ProductRepositoryInterface::class)->get($sku, false, $store->getId(), true);
    $quote->addProduct($product, new DataObject(['qty' => 1]));

    $address = [
        'firstname' => 'Fixture', 'lastname' => 'Customer', 'street' => '1 Test Street',
        'city' => 'Los Angeles', 'country_id' => 'US', 'region_id' => 12, 'postcode' => '90001',
        'telephone' => '5550100', 'email' => $key . EMAIL_DOMAIN,
    ];
    $quote->getBillingAddress()->addData($address);
    $quote->getShippingAddress()->addData($address)
        ->setCollectShippingRates(true)->collectShippingRates()
        ->setShippingMethod('flatrate_flatrate');
    $quote->setPaymentMethod('checkmo');
    $quote->setInventoryProcessed(false);
    $carts = $om->get(CartRepositoryInterface::class);
    $carts->save($quote); // the payment needs a persisted quote before importData()
    $quote->getPayment()->setQuote($quote)->importData(['method' => 'checkmo']);
    $quote->collectTotals();
    $carts->save($quote);

    /** @var Order $order */
    $order = $om->get(QuoteManagement::class)->submit($quote);

    return $order;
};

$invoice = static function (Order $order) use ($om): void {
    $inv = $om->get(InvoiceService::class)->prepareInvoice($order);
    $inv->setRequestedCaptureCase(\Magento\Sales\Model\Order\Invoice::CAPTURE_OFFLINE)->register();
    $inv->getOrder()->setIsInProcess(true); // lets the order state handler move it to processing
    $om->create(Transaction::class)->addObject($inv)->addObject($inv->getOrder())->save();
};

$ship = static function (Order $order) use ($om): void {
    $converter = $om->get(OrderConverter::class);
    $shipment = $converter->toShipment($order);
    foreach ($order->getAllItems() as $item) {
        if ($item->canShip() && !$item->getIsVirtual()) {
            $shipment->addItem($converter->itemToShipmentItem($item)->setQty($item->getQtyToShip()));
        }
    }
    $track = $om->get(TrackFactory::class)->create()
        ->setCarrierCode('custom')->setTitle('Fixture Carrier')->setTrackNumber('FIX-TRACK-10');
    $shipment->addTrack($track);
    $shipment->register();
    $shipment->getOrder()->setIsInProcess(true);
    $om->create(Transaction::class)->addObject($shipment)->addObject($shipment->getOrder())->save();
};

// Offline credit memo of one unit (the order has a single line of qty 1 → full refund of the item,
// shipping kept, so a second run finds nothing left to refund and skips).
$refund = static function (Order $order) use ($om): void {
    if ($order->getTotalRefunded() > 0 || !$order->canCreditmemo()) {
        return;
    }
    $memo = $om->get(CreditmemoFactory::class)->createByOrder($order, ['shipping_amount' => 0, 'adjustment_positive' => 0, 'adjustment_negative' => 0]);
    $om->get(CreditmemoService::class)->refund($memo, true);
};

$tz = new DateTimeZone((string)$config->getValue('general/locale/timezone', 'store', 'default'));
$manifest = ['timezone' => $tz->getName(), 'orders' => []];

foreach ($plan as $key => [$storeCode, $sku, $status, $daysAgo, $localTime]) {
    $entityId = (int)$db->fetchOne("SELECT entity_id FROM $orderTable WHERE customer_email = ?", [$key . EMAIL_DOMAIN]);
    if ($entityId === 0) {
        $order = $placeOrder($key, $storeCode, $sku);
        if ($status === 'processing' || $status === 'complete') {
            $invoice($orderRepository->get($order->getEntityId()));
        }
        if ($status === 'complete') {
            $ship($orderRepository->get($order->getEntityId()));
        }
        if ($status === 'canceled') {
            $o = $orderRepository->get($order->getEntityId());
            $o->cancel();
            $orderRepository->save($o);
        }
        $entityId = (int)$order->getEntityId();
    }

    if ($status === 'processing') {
        $refund($orderRepository->get($entityId));
        // Nothing left to ship after the refund, so Magento closes the order; keep the known status.
        // (Straight in the DB: the repository's state resolver would close it again on save.)
        $db->update($orderTable, ['state' => Order::STATE_PROCESSING, 'status' => Order::STATE_PROCESSING], ['entity_id = ?' => $entityId]);
        $db->update($gridTable, ['status' => Order::STATE_PROCESSING], ['entity_id = ?' => $entityId]);
    }

    // Repair runs from before the invoice fix: invoiced but still "new/pending".
    $o = $orderRepository->get($entityId);
    if ($status === 'processing' && $o->getState() === Order::STATE_NEW && $o->hasInvoices()) {
        $o->setState(Order::STATE_PROCESSING)->setStatus(Order::STATE_PROCESSING);
        $orderRepository->save($o);
    }

    $local = new DateTimeImmutable('today ' . $localTime, $tz);
    $local = $local->modify('-' . $daysAgo . ' days');
    $utc = $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    // Documentation-range IPs (RFC 5737) so PII tests can prove they never leak.
    $db->update(
        $orderTable,
        ['created_at' => $utc, 'updated_at' => $utc, 'remote_ip' => '203.0.113.7', 'x_forwarded_for' => '198.51.100.1'],
        ['entity_id = ?' => $entityId]
    );
    $db->update($gridTable, ['created_at' => $utc, 'updated_at' => $utc], ['entity_id = ?' => $entityId]);

    // Shipments from runs before tracking was added: give them the known tracking number.
    if ($status === 'complete') {
        $o = $orderRepository->get($entityId);
        foreach ($o->getShipmentsCollection() as $shipment) {
            if (count($shipment->getTracks()) === 0) {
                $track = $om->get(TrackFactory::class)->create()
                    ->setCarrierCode('custom')->setTitle('Fixture Carrier')->setTrackNumber('FIX-TRACK-10')
                    ->setParentId($shipment->getId())->setOrderId($entityId);
                $om->get(ShipmentTrackRepositoryInterface::class)->save($track);
            }
        }
    }

    // Documents get the order's date, so date-window tests have known answers.
    $documents = [];
    foreach (['invoice' => 'sales_invoice', 'shipment' => 'sales_shipment', 'creditmemo' => 'sales_creditmemo'] as $kind => $table) {
        $t = $om->get(ResourceConnection::class)->getTableName($table);
        $db->update($t, ['created_at' => $utc, 'updated_at' => $utc], ['order_id = ?' => $entityId]);
        $db->update($om->get(ResourceConnection::class)->getTableName($table . '_grid'), ['created_at' => $utc, 'updated_at' => $utc], ['order_id = ?' => $entityId]);
        $documents[$kind] = $db->fetchAll("SELECT entity_id, increment_id FROM $t WHERE order_id = ? ORDER BY entity_id", [$entityId]);
    }

    $row = $db->fetchRow("SELECT entity_id, increment_id, store_id, status, created_at FROM $orderTable WHERE entity_id = ?", [$entityId]);
    $manifest['orders'][$key] = [
        'entity_id' => (int)$row['entity_id'],
        'increment_id' => $row['increment_id'],
        'store_code' => $storeCode,
        'status' => $row['status'],
        'created_at_utc' => $row['created_at'],
        'created_at_local' => $local->format('Y-m-d H:i:s'),
        'sku' => $sku,
        'documents' => $documents,
    ];
}

// Same increment_id in two stores (unique key is increment_id + store_id).
$dupInc = $manifest['orders']['today_0030']['increment_id'];
$dupId = $manifest['orders']['second_dup']['entity_id'];
$db->update($orderTable, ['increment_id' => $dupInc], ['entity_id = ?' => $dupId]);
$db->update($gridTable, ['increment_id' => $dupInc], ['entity_id = ?' => $dupId]);
$manifest['orders']['second_dup']['increment_id'] = $dupInc;

file_put_contents(MANIFEST, json_encode($manifest, JSON_PRETTY_PRINT) . "\n");
echo json_encode($manifest, JSON_PRETTY_PRINT) . "\n";
