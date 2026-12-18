<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Output;

use Beehexa\McpServer\Model\Privacy\PiiPolicy;
use Beehexa\McpServer\Model\Tool\SalesDocument\DocumentKindInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Sales\Api\Data\OrderAddressInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderAddressRepositoryInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Invoice / shipment / credit memo → array for MCP output, by ALLOWLIST (same rule as OrderMapper):
 * common header, the kind's own fields, line items. Addresses and comments only when the PII policy
 * allows; payment transaction ids are never emitted.
 */
class SalesDocumentMapper
{
    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly TimezoneInterface $timezone,
        private readonly PiiPolicy $piiPolicy,
        private readonly OrderAddressRepositoryInterface $addressRepository
    ) {
    }

    /**
     * @param OrderInterface|null $order the document's order, when already loaded (for order_increment_id)
     * @return array<string, mixed>
     */
    public function toArray(DocumentKindInterface $kind, object $document, ?OrderInterface $order): array
    {
        $out = $this->header($kind, $document, $order) + $kind->fields($document);
        $out['items'] = $kind->items($document);

        if ($this->piiPolicy->isExposed()) {
            $this->piiPolicy->markReturned();
            $out['billing_address'] = $this->address($document->getBillingAddressId());
            $out['shipping_address'] = $this->address($document->getShippingAddressId());
            $out['comments'] = [];
            foreach ($kind->comments($document) as $comment) {
                $out['comments'][] = [
                    'created_at' => $this->utc($comment->getCreatedAt()),
                    'comment' => $comment->getComment(),
                ];
            }
        }

        return $out;
    }

    /**
     * Compact row for lists: header + kind fields, no line items, no PII.
     *
     * @return array<string, mixed>
     */
    public function toSummary(DocumentKindInterface $kind, object $document, ?OrderInterface $order): array
    {
        return $this->header($kind, $document, $order) + $kind->fields($document);
    }

    /**
     * @return array<string, mixed>
     */
    private function header(DocumentKindInterface $kind, object $document, ?OrderInterface $order): array
    {
        $storeId = (int)$document->getStoreId();
        $storeTz = (string)$this->timezone->getConfigTimezone(ScopeInterface::SCOPE_STORE, $storeId);

        return [
            'entity_id' => (int)$document->getEntityId(),
            'increment_id' => (string)$document->getIncrementId(),
            'order_id' => (int)$document->getOrderId(),
            'order_increment_id' => $order === null ? null : (string)$order->getIncrementId(),
            'store_id' => $storeId,
            'store_code' => $this->storeCode($storeId),
            'created_at' => $this->utc($document->getCreatedAt()),
            'created_at_local' => $this->local($document->getCreatedAt(), $storeTz),
            'updated_at' => $this->utc($document->getUpdatedAt()),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function address(mixed $addressId): ?array
    {
        if ($addressId === null || (int)$addressId === 0) {
            return null;
        }
        try {
            $address = $this->addressRepository->get((int)$addressId);
        } catch (NoSuchEntityException) {
            return null;
        }

        return $this->addressFields($address);
    }

    /**
     * @return array<string, mixed>
     */
    private function addressFields(OrderAddressInterface $address): array
    {
        return [
            'firstname' => $address->getFirstname(),
            'lastname' => $address->getLastname(),
            'company' => $address->getCompany(),
            'street' => $address->getStreet(),
            'city' => $address->getCity(),
            'region' => $address->getRegion(),
            'postcode' => $address->getPostcode(),
            'country_id' => $address->getCountryId(),
            'telephone' => $address->getTelephone(),
        ];
    }

    private function storeCode(int $storeId): ?string
    {
        try {
            return (string)$this->storeManager->getStore($storeId)->getCode();
        } catch (\Exception) {
            return null;
        }
    }

    private function utc(?string $dbTime): ?string
    {
        if ($dbTime === null || $dbTime === '') {
            return null;
        }

        return (new \DateTimeImmutable($dbTime, new \DateTimeZone('UTC')))->format(\DATE_ATOM);
    }

    private function local(?string $dbTime, string $tz): ?string
    {
        if ($dbTime === null || $dbTime === '' || $tz === '') {
            return null;
        }

        return (new \DateTimeImmutable($dbTime, new \DateTimeZone('UTC')))
            ->setTimezone(new \DateTimeZone($tz))
            ->format(\DATE_ATOM);
    }
}
