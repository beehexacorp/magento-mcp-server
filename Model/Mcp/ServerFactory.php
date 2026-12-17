<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Mcp;

use Beehexa\McpServer\Model\Auth\RequestContext;
use Beehexa\McpServer\Model\Config;
use Beehexa\McpServer\Model\OAuth\Scope;
use Beehexa\McpServer\Model\Tool\ToolPool;
use GuzzleHttp\Psr7\HttpFactory;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Server;
use Mcp\Server\Builder;
use Mcp\Server\Transport\Http\Middleware\CorsMiddleware;
use Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware;
use Mcp\Server\Transport\StreamableHttpTransport;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

/**
 * Serves one MCP HTTP request.
 *
 * Both protocol eras, no server-side state (decided after the Task 3 spike,
 * 2026-12-10): Builder::build() wires the handshake era (`initialize`, used by
 * MCP Inspector 2.18 and other pre-2026-07-28 clients) and the modern per-request
 * `_meta` era (Claude Code) onto StreamableHttpTransport, which picks per request.
 * Builder::setSession() is deliberately NOT called, so the handshake era runs
 * sessionless: no Mcp-Session-Id is issued, each request gets an ephemeral
 * session, and GET/DELETE are 405 — one JSON-RPC message in, one response out,
 * which fits PHP-FPM.
 */
class ServerFactory
{
    public const SERVER_NAME = 'beehexa-magento-mcp';
    public const SERVER_VERSION = '0.1.0';

    /** Our own body cap runs first in the controller; this is the SDK's backstop. */
    private const MAX_BODY_BYTES = 262144;

    public function __construct(
        private readonly AllowedHostsProvider $allowedHosts,
        private readonly LoggerInterface $logger,
        private readonly ToolPool $toolPool,
        private readonly RequestContext $requestContext,
        private readonly Config $config
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $http = new HttpFactory();
        $transport = new StreamableHttpTransport(
            $request,
            $http,
            $http,
            $this->logger,
            [
                // No allowed origins: server-to-server API, browsers get no CORS grant.
                new CorsMiddleware(),
                new DnsRebindingProtectionMiddleware($this->allowedHosts->hosts(), [], $http, $http),
            ],
            self::MAX_BODY_BYTES
        );

        return $this->buildServer()->run($transport);
    }

    private function buildServer(): Server
    {
        $builder = (new Builder())
            ->setServerInfo(
                self::SERVER_NAME,
                self::SERVER_VERSION,
                'Read-only access to this Magento store\'s orders, products and inventory.'
            )
            ->setLogger($this->logger)
            ->setInstructions('Read-only Magento store data. No tool can create, change or delete anything.');

        $this->registerTools($builder);

        return $builder->build();
    }

    private function registerTools(Builder $builder): void
    {
        // Read-only by construction: every tool gets the same annotations, no write tool exists.
        $annotations = new ToolAnnotations(readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false);

        // Only the tools this request may use are registered: the rest are absent from tools/list and
        // calling one is "tool not found".
        $oauth = $this->config->isOAuthEnabled();
        foreach ($this->toolPool->forToken($this->requestContext->getToken()) as $tool) {
            $scope = Scope::forTool($tool->getName());
            $builder->addTool(
                [$tool, 'execute'],
                $tool->getName(),
                $tool->getTitle(),
                $tool->getDescription(),
                $annotations,
                $tool->getInputSchema(),
                // Connectors (ChatGPT reads this) learn which scope each tool needs.
                meta: $oauth && $scope !== null ? ['securitySchemes' => [['type' => 'oauth2', 'scopes' => [$scope]]]] : null
            );
        }
    }
}
