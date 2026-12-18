<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Controller\Health;

use Beehexa\McpServer\Model\Config;
use Beehexa\McpServer\Model\Http\RequestHost;
use Beehexa\McpServer\Model\OAuth\Issuer;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;

/**
 * GET /beehexa-mcp/health: for uptime monitors and the admin "Check connector setup".
 *
 * No token needed; tells nothing a connector could not learn from discovery anyway. "issuer" is the
 * scheme and host this request would get in OAuth URLs: an "http://" issuer on an https store means
 * the SSL offloader header is not configured. Like the MCP endpoint it answers 404 when the endpoint
 * is disabled or the request is for a host that is not a store host.
 */
class Index implements HttpGetActionInterface
{
    public function __construct(
        private readonly HttpRequest $request,
        private readonly JsonFactory $jsonFactory,
        private readonly RawFactory $rawFactory,
        private readonly Config $config,
        private readonly RequestHost $requestHost
    ) {
    }

    public function execute(): ResultInterface
    {
        $host = $this->requestHost->storeHost($this->request);
        if (!$this->config->isEnabled() || $host === null) {
            return $this->headers($this->rawFactory->create()->setHttpResponseCode(404)->setContents(''));
        }

        return $this->headers($this->jsonFactory->create()->setData([
            'status' => 'ok',
            'time' => gmdate('c'),
            'endpoint' => Issuer::MCP_PATH,
            'connectors' => $this->config->isOAuthEnabled(),
            'issuer' => $this->requestHost->scheme($this->request) . '://' . strtolower($host),
        ]));
    }

    /**
     * @template T of Raw|Json
     * @param T $result
     * @return T
     */
    private function headers(Raw|Json $result): Raw|Json
    {
        $result->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0', true);
        $result->setHeader('X-Robots-Tag', 'noindex, nofollow', true);

        return $result;
    }
}
