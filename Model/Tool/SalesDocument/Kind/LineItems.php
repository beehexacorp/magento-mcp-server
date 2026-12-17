<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Tool\SalesDocument\Kind;


/**
 * Line items of invoices, shipments and credit memos share the same allowlist.
 */
trait LineItems
{
    /**
     * @return list<array<string, mixed>>
     */
    public function items(object $document): array
    {
        $out = [];
        foreach ($document->getItems() ?? [] as $item) {
            $out[] = [
                'sku' => (string)$item->getSku(),
                'name' => (string)$item->getName(),
                'qty' => self::amount($item->getQty()),
                'price' => self::amount($item->getPrice()),
                'row_total' => method_exists($item, 'getRowTotal') ? self::amount($item->getRowTotal()) : null,
            ];
        }

        return $out;
    }

    private static function amount(mixed $value): ?float
    {
        return $value === null || $value === '' ? null : (float)$value;
    }
}
