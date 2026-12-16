<?php
/**
 * Dev fixture: a second WEBSITE for the per-token website-scope tests (needs sample data, MSI on).
 *
 * Creates once, then reuses:
 *   website mcp_b2b → store group "MCP B2B Store" → store view mcp_b2b_en
 *   source mcp_b2b_src + stock "MCP B2B Stock" (sales channel: website mcp_b2b only)
 *   product MCP-B2B-ONLY (simple, website mcp_b2b only), 3 units at mcp_b2b_src; its name on the BASE default
 *     store view is "LEAK base store view name" (must never reach a token limited to mcp_b2b)
 *   one guest order in mcp_b2b_en for MCP-B2B-ONLY, re-dated to 50 days ago on every run
 *     → its reservation leaves salable qty 2 on MCP B2B Stock
 * Writes var/mcp-fixture-websites.json. Requires system/smtp/disable=1 (no mail).
 *
 *   php dev-modules/magento-mcp-server/dev/fixtures/websites.php     (from the Magento root)
 */
declare(strict_types=1);

use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer as EventObserver;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\InventoryApi\Api\Data\SourceInterfaceFactory;
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryApi\Api\Data\StockInterfaceFactory;
use Magento\InventoryApi\Api\Data\StockSourceLinkInterfaceFactory;
use Magento\InventoryApi\Api\SourceRepositoryInterface;
use Magento\InventoryApi\Api\StockRepositoryInterface;
use Magento\InventoryApi\Api\StockSourceLinksSaveInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterfaceFactory;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\QuoteFactory;
use Magento\Quote\Model\QuoteManagement;
use Magento\SalesSequence\Observer\SequenceCreatorObserver;
use Magento\Store\Model\GroupFactory;
use Magento\Store\Model\ResourceModel\Group as GroupResource;
use Magento\Store\Model\ResourceModel\Store as StoreResource;
use Magento\Store\Model\ResourceModel\Website as WebsiteResource;
use Magento\Store\Model\StoreFactory;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\WebsiteFactory;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require getcwd() . '/app/bootstrap.php';

const WEBSITE = 'mcp_b2b';
const STORE = 'mcp_b2b_en';
const SOURCE = 'mcp_b2b_src';
const STOCK_NAME = 'MCP B2B Stock';
const SKU = 'MCP-B2B-ONLY';
const EMAIL = 'b2b_order@mcp-fixture.example.test';
const MANIFEST = 'var/mcp-fixture-websites.json';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
if (!$om->get(ScopeConfigInterface::class)->isSetFlag('system/smtp/disable')) {
    fwrite(STDERR, "Refusing to place orders while e-mail is enabled. Run: bin/magento config:set system/smtp/disable 1\n");
    exit(1);
}
$storeManager = $om->get(StoreManagerInterface::class);
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();

// --- website / group / store view ------------------------------------------------------------
$website = $om->get(WebsiteFactory::class)->create()->load(WEBSITE, 'code');
if (!$website->getId()) {
    $website->setCode(WEBSITE)->setName('MCP B2B')->setSortOrder(10);
    $om->get(WebsiteResource::class)->save($website);
}
$group = $om->get(GroupFactory::class)->create()->load($website->getDefaultGroupId() ?: 0);
if (!$group->getId()) {
    $defaultGroup = $storeManager->getGroup($storeManager->getStore('default')->getStoreGroupId());
    $group->setWebsiteId($website->getId())->setName('MCP B2B Store')->setCode('mcp_b2b_group')
        ->setRootCategoryId($defaultGroup->getRootCategoryId());
    $om->get(GroupResource::class)->save($group);
    $website->setDefaultGroupId($group->getId());
    $om->get(WebsiteResource::class)->save($website);
}
$store = $om->get(StoreFactory::class)->create()->load(STORE, 'code');
if (!$store->getId()) {
    $store->setCode(STORE)->setName('MCP B2B English')->setWebsiteId($website->getId())
        ->setGroupId($group->getId())->setIsActive(1)->setSortOrder(10);
    $om->get(StoreResource::class)->save($store);
    $group->setDefaultStoreId($store->getId());
    $om->get(GroupResource::class)->save($group);
}
$storeManager->reinitStores();
$store = $om->get(StoreFactory::class)->create()->load(STORE, 'code');
// Sales sequences without the store_add event (its CatalogSearch observer needs a search engine).
if (!$db->isTableExists($resource->getTableName('sequence_order_' . $store->getId()))) {
    $om->get(SequenceCreatorObserver::class)->execute(new EventObserver(['store' => $store]));
}

// --- source + stock ----------------------------------------------------------------------------
$sources = $om->get(SourceRepositoryInterface::class);
try {
    $sources->get(SOURCE);
} catch (NoSuchEntityException) {
    $source = $om->get(SourceInterfaceFactory::class)->create();
    // MSI data setters return void: no chaining.
    $source->setSourceCode(SOURCE);
    $source->setName('MCP B2B Warehouse');
    $source->setEnabled(true);
    $source->setCountryId('US');
    $source->setPostcode('90001');
    $sources->save($source);
}

$stockId = (int)$db->fetchOne(
    'SELECT stock_id FROM ' . $resource->getTableName('inventory_stock') . ' WHERE name = ?',
    [STOCK_NAME]
);
if ($stockId === 0) {
    $channel = $om->get(SalesChannelInterfaceFactory::class)->create();
    $channel->setType(SalesChannelInterface::TYPE_WEBSITE);
    $channel->setCode(WEBSITE);
    $stock = $om->get(StockInterfaceFactory::class)->create();
    $stock->setName(STOCK_NAME);
    $stock->getExtensionAttributes()->setSalesChannels([$channel]);
    $stockId = (int)$om->get(StockRepositoryInterface::class)->save($stock);

    $link = $om->get(StockSourceLinkInterfaceFactory::class)->create();
    $link->setStockId($stockId);
    $link->setSourceCode(SOURCE);
    $link->setPriority(1);
    $om->get(StockSourceLinksSaveInterface::class)->execute([$link]);
}

// --- product only on the B2B website ----------------------------------------------------------
$products = $om->get(ProductRepositoryInterface::class);
try {
    $product = $products->get(SKU);
} catch (NoSuchEntityException) {
    $product = $om->get(ProductInterfaceFactory::class)->create();
    $product->setSku(SKU)->setName('MCP B2B Only Product')->setAttributeSetId(4)->setTypeId('simple')
        ->setPrice(10)->setWeight(1)->setStatus(Status::STATUS_ENABLED)
        ->setVisibility(Visibility::VISIBILITY_BOTH)->setWebsiteIds([(int)$website->getId()])
        ->setStockData(['use_config_manage_stock' => 1, 'qty' => 0, 'is_in_stock' => 1]);
    $products->save($product);
}
// A store-view value on the BASE website's default store view: a token limited to mcp_b2b must never see it,
// even when it calls the base website's URL (store-scoped values come from the current store).
$om->get(\Magento\Catalog\Model\ResourceModel\Product\Action::class)->updateAttributes(
    [(int)$products->get(SKU)->getId()],
    ['name' => 'LEAK base store view name'],
    (int)$storeManager->getStore('default')->getId()
);

// Source item written directly: SourceItemsSaveInterface reindexes catalog search when saleability
// changes, and this stack has no search engine.
$db->insertOnDuplicate(
    $resource->getTableName('inventory_source_item'),
    ['source_code' => SOURCE, 'sku' => SKU, 'quantity' => 3, 'status' => SourceItemInterface::STATUS_IN_STOCK],
    ['quantity', 'status']
);

// Stock index for the new stock (indexers run on schedule on this stack).
$om->get(IndexerRegistry::class)->get('inventory')->reindexAll();

// --- one order on the B2B website -------------------------------------------------------------
$orderTable = $resource->getTableName('sales_order');
$gridTable = $resource->getTableName('sales_order_grid');
$entityId = (int)$db->fetchOne("SELECT entity_id FROM $orderTable WHERE customer_email = ?", [EMAIL]);
if ($entityId === 0) {
    $storeManager->setCurrentStore($store->getId());
    $quote = $om->get(QuoteFactory::class)->create();
    $quote->setStore($store)->setCurrency();
    $quote->setCustomerIsGuest(true)->setCustomerEmail(EMAIL)
        ->setCustomerFirstname('Fixture')->setCustomerLastname('B2b');
    $quote->addProduct($products->get(SKU, false, $store->getId(), true), new DataObject(['qty' => 1]));
    $address = [
        'firstname' => 'Fixture', 'lastname' => 'Customer', 'street' => '1 Test Street',
        'city' => 'Los Angeles', 'country_id' => 'US', 'region_id' => 12, 'postcode' => '90001',
        'telephone' => '5550100', 'email' => EMAIL,
    ];
    $quote->getBillingAddress()->addData($address);
    $quote->getShippingAddress()->addData($address)
        ->setCollectShippingRates(true)->collectShippingRates()->setShippingMethod('flatrate_flatrate');
    $quote->setPaymentMethod('checkmo');
    $quote->setInventoryProcessed(false);
    $carts = $om->get(CartRepositoryInterface::class);
    $carts->save($quote);
    $quote->getPayment()->setQuote($quote)->importData(['method' => 'checkmo']);
    $quote->collectTotals();
    $carts->save($quote);
    $entityId = (int)$om->get(QuoteManagement::class)->submit($quote)->getEntityId();
}
// 50 days ago: outside list_orders' default 7-day window, so the other order tests are unaffected.
$utc = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-50 days')->format('Y-m-d 12:00:00');
$db->update($orderTable, ['created_at' => $utc, 'updated_at' => $utc], ['entity_id = ?' => $entityId]);
$db->update($gridTable, ['created_at' => $utc, 'updated_at' => $utc], ['entity_id = ?' => $entityId]);

$row = $db->fetchRow("SELECT entity_id, increment_id, store_id, created_at FROM $orderTable WHERE entity_id = ?", [$entityId]);
$resolved = $om->get(StockResolverInterface::class)->execute(SalesChannelInterface::TYPE_WEBSITE, WEBSITE);
$manifest = [
    'website' => WEBSITE,
    'website_id' => (int)$website->getId(),
    'store' => STORE,
    'store_id' => (int)$store->getId(),
    'source' => SOURCE,
    'stock_id' => $stockId,
    'stock_resolved_for_website' => (int)$resolved->getStockId(),
    'sku' => SKU,
    'order' => [
        'entity_id' => (int)$row['entity_id'],
        'increment_id' => $row['increment_id'],
        'created_at_utc' => $row['created_at'],
    ],
];
file_put_contents(MANIFEST, json_encode($manifest, JSON_PRETTY_PRINT) . "\n");
echo json_encode($manifest, JSON_PRETTY_PRINT) . "\n";
