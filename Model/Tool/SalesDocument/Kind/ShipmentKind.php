<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Tool\SalesDocument\Kind;

use Beehexa\McpServer\Model\Tool\SalesDocument\DocumentKindInterface;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Api\SearchResultsInterface;
use Magento\Sales\Api\Data\ShipmentInterface;
use Magento\Sales\Api\ShipmentRepositoryInterface;

class ShipmentKind implements DocumentKindInterface
{
    use LineItems;

    public function __construct(private readonly ShipmentRepositoryInterface $repository)
    {
    }

    public function key(): string
    {
        return 'shipment';
    }

    public function plural(): string
    {
        return 'shipments';
    }

    public function label(): string
    {
        return 'shipment';
    }

    public function get(int $entityId): object
    {
        return $this->repository->get($entityId);
    }

    public function getList(SearchCriteriaInterface $criteria): SearchResultsInterface
    {
        return $this->repository->getList($criteria);
    }

    public function statusField(): string
    {
        return ShipmentInterface::SHIPMENT_STATUS;
    }

    public function statusLabels(): array
    {
        return []; // Magento core leaves shipment_status unused (null)
    }

    /**
     * @param ShipmentInterface $document
     */
    public function fields(object $document): array
    {
        $tracks = [];
        foreach ($document->getTracks() ?? [] as $track) {
            $tracks[] = [
                'carrier_code' => (string)$track->getCarrierCode(),
                'title' => (string)$track->getTitle(),
                'track_number' => (string)$track->getTrackNumber(),
            ];
        }
        $extension = $document->getExtensionAttributes();

        return [
            'total_qty' => self::amount($document->getTotalQty()),
            'total_weight' => self::amount($document->getTotalWeight()),
            'tracks' => $tracks,
            // MSI source the shipment was fulfilled from (null without MSI).
            'source_code' => $extension !== null && method_exists($extension, 'getSourceCode') ? $extension->getSourceCode() : null,
        ];
    }

    /**
     * @param ShipmentInterface $document
     */
    public function comments(object $document): array
    {
        return array_values($document->getComments() ?? []);
    }
}
