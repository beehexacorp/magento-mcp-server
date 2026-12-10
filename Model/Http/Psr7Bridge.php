<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Http;

use Beehexa\McpServer\Model\Mcp\AllowedHostsProvider;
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
        private readonly AllowedHostsProvider $allowedHosts,
        private readonly RawFactory $rawFactory
    ) {
    }

    public function toPsrRequest(HttpRequest $request, string $body): ServerRequestInterface
    {
        $headers = [];
        foreach ($request->getHeaders() as $header) {
            $headers[$header->getFieldName()][] = $header->getFieldValue();
        }

        $host = $this->effectiveHost($request);
        if ($host !== null) {
            $headers['Host'] = [$host];
        }

        $uri = ($request->isSecure() ? 'https' : 'http') . '://' . ($host ?? 'localhost')
            . $request->getRequestUri();

        return new ServerRequest($request->getMethod(), $uri, $headers, $body, '1.1', $_SERVER);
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

    /**
     * Behind a reverse proxy the Host header may carry the upstream's internal
     * name while the public host travels in X-Forwarded-Host. If the Host header
     * is not a store host but the (first) forwarded host is, use the forwarded
     * one. Requests are still Bearer-authenticated, so this only relaxes the
     * DNS-rebinding defence-in-depth check, never access control.
     */
    private function effectiveHost(HttpRequest $request): ?string
    {
        $host = (string)$request->getHeader('Host');
        if ($host !== '' && $this->allowedHosts->isAllowed($host)) {
            return $host;
        }

        $forwarded = trim(explode(',', (string)$request->getHeader('X-Forwarded-Host'))[0]);
        if ($forwarded !== '' && $this->allowedHosts->isAllowed($forwarded)) {
            return $forwarded;
        }

        return $host !== '' ? $host : null;
    }
}
