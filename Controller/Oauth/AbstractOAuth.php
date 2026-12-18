<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Controller\Oauth;

use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\Raw;

/**
 * Base of the OAuth endpoints under /beehexa-mcp/oauth/: machine clients, no form key, no cache,
 * 404 unless connectors are enabled and the request came for a store host.
 */
abstract class AbstractOAuth implements CsrfAwareActionInterface
{
    /** @var HttpRequest */
    protected readonly HttpRequest $request;
    /** @var string|null issuer of the current request, set by execute() */
    protected ?string $issuerUrl = null;

    public function __construct(protected readonly Context $context)
    {
        $this->request = $context->request;
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    /** 404 result when OAuth is off or the host is unknown; null (and $this->issuerUrl set) otherwise. */
    protected function requireIssuer(): ?Raw
    {
        $this->issuerUrl = $this->context->config->isOAuthEnabled() ? $this->context->issuer->fromRequest($this->request) : null;

        return $this->issuerUrl === null ? $this->noCache($this->context->rawFactory->create()->setHttpResponseCode(404)->setContents('')) : null;
    }

    protected function methodNotAllowed(string $allow): Raw
    {
        return $this->noCache($this->context->rawFactory->create()->setHttpResponseCode(405)->setHeader('Allow', $allow, true)->setContents(''));
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function json(int $status, array $data): Json
    {
        return $this->noCache($this->context->jsonFactory->create()->setHttpResponseCode($status)->setData($data));
    }

    /** RFC 6749 §5.2 style error body. */
    protected function oauthError(int $status, string $error, string $description): Json
    {
        return $this->json($status, ['error' => $error, 'error_description' => $description]);
    }

    /**
     * @template T of Raw|Json
     * @param T $result
     * @return T
     */
    protected function noCache(Raw|Json $result): Raw|Json
    {
        $result->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0', true);
        $result->setHeader('Pragma', 'no-cache', true);
        $result->setHeader('X-Robots-Tag', 'noindex, nofollow', true);

        return $result;
    }
}
