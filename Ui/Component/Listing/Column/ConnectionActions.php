<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Ui\Component\Listing\Column;

use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;

/**
 * "Revoke" on active connections (POST with form key, after a confirmation).
 */
class ConnectionActions extends Column
{
    /**
     * @param array<mixed> $components
     * @param array<string, mixed> $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly UrlInterface $urlBuilder,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    public function prepareDataSource(array $dataSource): array
    {
        foreach ($dataSource['data']['items'] ?? [] as &$item) {
            if (!empty($item['revoked_at']) || !isset($item['grant_id'])) {
                continue;
            }
            $item[$this->getData('name')]['revoke'] = [
                'href' => $this->urlBuilder->getUrl('beehexa_mcp/connections/revoke', ['id' => $item['grant_id']]),
                'label' => __('Revoke'),
                'confirm' => [
                    'title' => __('Revoke connection'),
                    'message' => __('%1 (%2) will lose access immediately. Continue?', $item['client_name'] ?? '', $item['username'] ?? ''),
                ],
                'post' => true,
            ];
        }

        return $dataSource;
    }
}
