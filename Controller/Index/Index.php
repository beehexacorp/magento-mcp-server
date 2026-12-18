<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Controller\Index;

use Beehexa\McpServer\Model\Audit\AuditLogger;
use Beehexa\McpServer\Model\Auth\BearerValidator;
use Beehexa\McpServer\Model\Auth\IpAllowlist;
use Beehexa\McpServer\Model\Auth\RequestContext;
use Beehexa\McpServer\Model\Auth\Token;
use Beehexa\McpServer\Model\Auth\TokenRepository;
use Beehexa\McpServer\Model\Config;
use Beehexa\McpServer\Model\Http\InvalidBodyException;
use Beehexa\McpServer\Model\Http\JsonRpcBodyParser;
use Beehexa\McpServer\Model\Http\Psr7Bridge;
use Beehexa\McpServer\Model\Http\RateLimiter;
use Beehexa\McpServer\Model\Mcp\ServerFactory;
use Beehexa\McpServer\Model\Notification\Notifier;
use Beehexa\McpServer\Model\OAuth\Issuer;
use Beehexa\McpServer\Model\OAuth\Metadata;
use Beehexa\McpServer\Model\OAuth\RequestAuthorizer;
use Beehexa\McpServer\Model\Privacy\PiiPolicy;
use Beehexa\McpServer\Model\Scope\ScopeGuard;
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
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Psr\Log\LoggerInterface;

/**
 * MCP endpoint: POST /beehexa-mcp.
 *
 * GET and DELETE are declared only so we can answer 405 ourselves: the stateless
 * transport has no SSE stream or session to open/close, and an SSE GET would hold
 * an FPM worker.
 */
class Index implements HttpPostActionInterface, HttpGetActionInterface, HttpDeleteActionInterface, CsrfAwareActionInterface
{
    /** JSON-RPC server-error range code for HTTP 429. */
    public const RATE_LIMITED = -32029;

    public function __construct(
        private readonly HttpRequest $request,
        private readonly JsonFactory $jsonFactory,
        private readonly RawFactory $rawFactory,
        private readonly JsonRpcBodyParser $bodyParser,
        private readonly Psr7Bridge $psr7Bridge,
        private readonly ServerFactory $serverFactory,
        private readonly LoggerInterface $logger,
        private readonly BearerValidator $bearerValidator,
        private readonly Config $config,
        private readonly RequestContext $requestContext,
        private readonly TokenRepository $tokenRepository,
        private readonly RateLimiter $rateLimiter,
        private readonly RemoteAddress $remoteAddress,
        private readonly AuditLogger $auditLogger,
        private readonly PiiPolicy $piiPolicy,
        private readonly ScopeGuard $scopeGuard,
        private readonly Issuer $issuer,
        private readonly Metadata $metadata,
        private readonly RequestAuthorizer $requestAuthorizer,
        private readonly IpAllowlist $ipAllowlist,
        private readonly Notifier $notifier
    ) {
    }

    public function execute(): ResultInterface
    {
        // Disabled in admin: behave as if the route did not exist, for every method and caller.
        if (!$this->config->isEnabled()) {
            return $this->noCache($this->rawFactory->create()->setHttpResponseCode(404)->setContents(''));
        }

        if (!$this->request->isPost()) {
            return $this->methodNotAllowed();
        }

        $startedAt = microtime(true);
        $ip = $this->clientIp();
        $userAgent = $this->request->getHeader('User-Agent') ?: null;

        // Authenticate before reading or decoding the body.
        // Valid tokens are never blocked by other clients' failures; wrong tokens are counted per IP.
        $token = $this->bearerValidator->authenticate($this->request);
        // A token used from an address outside its allowlist counts as a wrong token from that address.
        $wrongAddress = $token !== null && $token->ipAllowlist !== null && !$this->ipAllowlist->matches($ip, $token->ipAllowlist);
        if ($token === null || $wrongAddress) {
            $retryAfter = $this->limit('authfail:' . $ip, $this->config->getFailedAuthPerMinute());
            if ($retryAfter > 0) {
                $this->notifier->failedLoginFlood($ip, $this->config->getFailedAuthPerMinute()); // once per IP per hour

                return $this->tooManyRequests($retryAfter); // not audited: that is what a flood wants
            }
            $this->auditLogger->unauthorized($ip, $userAgent, 401, $startedAt, $wrongAddress ? 'Token not allowed from this address' : 'Unauthorized');

            return $this->jsonRpcError(401, -32001, 'Unauthorized')
                ->setHeader('WWW-Authenticate', $this->wwwAuthenticate(), true);
        }
        // OAuth access tokens are re-checked against the connection, the admin account and its ACL right now.
        $token = $this->requestAuthorizer->apply($token);
        if ($token === null) {
            $this->auditLogger->unauthorized($ip, $userAgent, 401, $startedAt);

            return $this->jsonRpcError(401, -32001, 'Unauthorized')
                ->setHeader('WWW-Authenticate', $this->wwwAuthenticate('invalid_token', 'The connection was revoked or the account may no longer connect.'), true);
        }
        $this->requestContext->setToken($token);
        $this->scopeGuard->alignCurrentStore();
        $this->touch($token);

        $retryAfter = $this->limit('token:' . $token->id, $token->rateLimit ?? $this->config->getRequestsPerMinute());
        if ($retryAfter > 0) {
            $this->auditLogger->rateLimited($token, $ip, $userAgent, $startedAt);

            return $this->tooManyRequests($retryAfter);
        }

        // One slow tool call must not hold a PHP worker for minutes (large catalogs, slow DB).
        $maxSeconds = $this->config->getMaxSeconds();
        if ($maxSeconds > 0) {
            set_time_limit($maxSeconds);
        }
        $body = (string)$this->request->getContent();
        try {
            $message = $this->bodyParser->parse($body, $this->request->getHeader('Content-Length') ?: null);
        } catch (InvalidBodyException $e) {
            $this->auditLogger->request($token, $ip, $userAgent, null, 400, null, $startedAt, false, $e->getMessage());

            return $this->jsonRpcError(400, $e->getJsonRpcCode(), $e->getMessage());
        }

        try {
            $response = $this->serverFactory->handle($this->psr7Bridge->toPsrRequest($this->request, $body));
        } catch (\Throwable $e) {
            // Never leak a stack trace to the agent; details go to the Magento log.
            $this->logger->error('Beehexa_McpServer: unhandled error serving MCP request', ['exception' => $e]);
            $this->auditLogger->request($token, $ip, $userAgent, $message, 500, null, $startedAt, false, 'Internal error');

            return $this->jsonRpcError(500, -32603, 'Internal error');
        }

        $stream = $response->getBody();
        // Streams that cannot be re-read (long-lived SSE) are not inspected; the outcome is then the HTTP status.
        $responseBody = $stream->isSeekable() ? (string)$stream : null;
        $this->auditLogger->request(
            $token,
            $ip,
            $userAgent,
            $message,
            $response->getStatusCode(),
            $responseBody,
            $startedAt,
            $this->piiPolicy->wasReturned()
        );

        return $this->noCache($this->psr7Bridge->toResult($response));
    }

    /**
     * With connectors enabled, the challenge points OAuth clients at the resource metadata (the MCP
     * spec's discovery entry point) and names the scopes; otherwise a plain Bearer challenge.
     */
    private function wwwAuthenticate(?string $error = null, ?string $description = null): string
    {
        $issuer = $this->config->isOAuthEnabled() ? $this->issuer->fromRequest($this->request) : null;
        $parts = ['realm="beehexa-mcp"'];
        if ($issuer !== null) {
            $parts[] = 'resource_metadata="' . Issuer::resourceMetadataUrl($issuer) . '"';
            $parts[] = 'scope="' . implode(' ', $this->metadata->scopesSupported()) . '"';
        }
        if ($error !== null) {
            $parts[] = 'error="' . $error . '"';
            $parts[] = 'error_description="' . str_replace('"', "'", (string)$description) . '"';
        }

        return 'Bearer ' . implode(', ', $parts);
    }

    /**
     * @return int seconds to wait, 0 = go ahead
     */
    private function limit(string $bucket, int $perMinute): int
    {
        try {
            return $this->rateLimiter->hit($bucket, $perMinute);
        } catch (\Throwable $e) {
            // A broken cache must not take the endpoint down: let the request through.
            $this->logger->warning('Beehexa_McpServer: rate limiter unavailable', ['exception' => $e]);

            return 0;
        }
    }

    private function clientIp(): string
    {
        return (string)$this->remoteAddress->getRemoteAddress() ?: 'unknown';
    }

    private function tooManyRequests(int $retryAfter): Json
    {
        return $this->jsonRpcError(429, self::RATE_LIMITED, 'Rate limit exceeded; retry after ' . $retryAfter . ' s')
            ->setHeader('Retry-After', (string)$retryAfter, true);
    }

    private function touch(Token $token): void
    {
        try {
            $this->tokenRepository->touch($token);
        } catch (\Throwable $e) {
            // Bookkeeping only: never fail the request over last_used_at.
            $this->logger->warning('Beehexa_McpServer: could not record token use', ['exception' => $e]);
        }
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
