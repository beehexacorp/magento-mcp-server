<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Http;

use GuzzleHttp\Psr7\ServerRequest;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Converts between Magento's HTTP request/result objects and PSR-7, which the
 * mcp/sdk transport speaks.
 */
class Psr7Bridge
{
    public function __construct(
        private readonly RequestHost $requestHost,
        private readonly RawFactory $rawFactory
    ) {
    }

    public function toPsrRequest(HttpRequest $request, string $body): ServerRequestInterface
    {
        $headers = [];
        foreach ($request->getHeaders() as $header) {
            $headers[$header->getFieldName()][] = $header->getFieldValue();
        }

        $host = $this->requestHost->effective($request);
        if ($host !== null) {
            $headers['Host'] = [$host];
        }

        $uri = ($request->isSecure() ? 'https' : 'http') . '://' . ($host ?? 'localhost')
            . $request->getRequestUri();

        return new ServerRequest($request->getMethod(), $uri, $headers, $body, '1.1', $request->getServer()->toArray());
    }

    public function toResult(ResponseInterface $response): Raw
    {
        $result = $this->rawFactory->create();
        $result->setHttpResponseCode($response->getStatusCode());
        foreach ($response->getHeaders() as $name => $values) {
            $result->setHeader($name, implode(', ', $values), true);
        }
        $result->setContents((string)$response->getBody());

        return $result;
    }
}
