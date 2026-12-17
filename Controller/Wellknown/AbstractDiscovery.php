<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Controller\Wellknown;

use Beehexa\McpServer\Model\Config;
use Beehexa\McpServer\Model\OAuth\Issuer;
use Beehexa\McpServer\Model\OAuth\Metadata;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;

/**
 * A discovery document: JSON for the issuer of the request's host; 404 when connectors are off or
 * the host is not a store host. Public (no auth), never cached by the store (no-store).
 */
abstract class AbstractDiscovery implements HttpGetActionInterface
{
    public function __construct(
        protected readonly HttpRequest $request,
        protected readonly JsonFactory $jsonFactory,
        protected readonly RawFactory $rawFactory,
        protected readonly Config $config,
        protected readonly Issuer $issuer,
        protected readonly Metadata $metadata
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    abstract protected function document(string $issuer): array;

    public function execute(): ResultInterface
    {
        $issuer = $this->config->isOAuthEnabled() ? $this->issuer->fromRequest($this->request) : null;
        if ($issuer === null) {
            return $this->headers($this->rawFactory->create()->setHttpResponseCode(404)->setContents(''));
        }

        return $this->headers($this->jsonFactory->create()->setData($this->document($issuer)));
    }

    /**
     * @template T of Raw|Json
     * @param T $result
     * @return T
     */
    private function headers(Raw|Json $result): Raw|Json
    {
        $result->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0', true);
        $result->setHeader('Pragma', 'no-cache', true);
        $result->setHeader('X-Robots-Tag', 'noindex, nofollow', true);
        // Browser-based clients read discovery documents cross-origin (GET only, no credentials).
        $result->setHeader('Access-Control-Allow-Origin', '*', true);

        return $result;
    }
}
