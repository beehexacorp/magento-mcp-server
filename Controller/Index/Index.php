<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Controller\Index;

use Beehexa\McpServer\Model\Http\InvalidBodyException;
use Beehexa\McpServer\Model\Http\JsonRpcBodyParser;
use Magento\Framework\App\Action\HttpDeleteActionInterface;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;

/**
 * MCP endpoint: POST /beehexa-mcp.
 *
 * GET and DELETE are declared only so we can answer 405 ourselves: the stateless
 * transport has no SSE stream or session to open/close, and an SSE GET would hold
 * an FPM worker.
 */
class Index implements HttpPostActionInterface, HttpGetActionInterface, HttpDeleteActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        private readonly HttpRequest $request,
        private readonly JsonFactory $jsonFactory,
        private readonly RawFactory $rawFactory,
        private readonly JsonRpcBodyParser $bodyParser
    ) {
    }

    public function execute(): ResultInterface
    {
        if (!$this->request->isPost()) {
            return $this->methodNotAllowed();
        }

        try {
            $this->bodyParser->parse(
                (string)$this->request->getContent(),
                $this->request->getHeader('Content-Length') ?: null
            );
        } catch (InvalidBodyException $e) {
            return $this->jsonRpcError(400, $e->getJsonRpcCode(), $e->getMessage());
        }

        // Stub until the mcp/sdk transport is wired in (Task 3).
        return $this->noCache($this->rawFactory->create()->setHttpResponseCode(200)->setContents(''));
    }

    /**
     * Bearer-token API endpoint: no form key / CSRF token is ever sent.
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    private function methodNotAllowed(): Raw
    {
        $result = $this->rawFactory->create()
            ->setHttpResponseCode(405)
            ->setHeader('Allow', 'POST', true)
            ->setContents('');

        return $this->noCache($result);
    }

    private function jsonRpcError(int $httpStatus, int $code, string $message): Json
    {
        $result = $this->jsonFactory->create()
            ->setHttpResponseCode($httpStatus)
            ->setData(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => $code, 'message' => $message]]);

        return $this->noCache($result);
    }

    /**
     * @template T of Raw|Json
     * @param T $result
     * @return T
     */
    private function noCache(Raw|Json $result): Raw|Json
    {
        $result->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0', true);
        $result->setHeader('Pragma', 'no-cache', true);
        $result->setHeader('X-Robots-Tag', 'noindex, nofollow', true);

        return $result;
    }
}
