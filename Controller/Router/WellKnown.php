<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Controller\Router;

use Beehexa\McpServer\Model\Config;
use Beehexa\McpServer\Model\OAuth\Issuer;
use Magento\Framework\App\ActionFactory;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Router\ActionList;
use Magento\Framework\App\Route\ConfigInterface as RouteConfig;
use Magento\Framework\App\RouterInterface;

/**
 * Serves the OAuth discovery documents at their fixed root paths with this module's frontend
 * actions (resolved directly, like Magento's own /.well-known/security.txt router). Only matches
 * when connectors are enabled; otherwise the paths stay 404.
 *
 *   /.well-known/oauth-protected-resource[/beehexa-mcp]  → beehexa-mcp/wellknown/protectedresource
 *   /.well-known/oauth-authorization-server              → beehexa-mcp/wellknown/authorizationserver
 *   /.well-known/openid-configuration                    → beehexa-mcp/wellknown/authorizationserver
 */
class WellKnown implements RouterInterface
{
    private const ROUTES = [
        Issuer::PRM_PATH => 'protectedresource',
        Issuer::PRM_PATH . Issuer::MCP_PATH => 'protectedresource',
        Issuer::AS_METADATA_PATH => 'authorizationserver',
        Issuer::OIDC_METADATA_PATH => 'authorizationserver',
    ];

    public function __construct(
        private readonly ActionFactory $actionFactory,
        private readonly ActionList $actionList,
        private readonly RouteConfig $routeConfig,
        private readonly Config $config
    ) {
    }

    public function match(RequestInterface $request): ?ActionInterface
    {
        $path = '/' . trim((string)$request->getPathInfo(), '/');
        $action = self::ROUTES[$path] ?? null;
        if ($action === null || !$this->config->isOAuthEnabled()) {
            return null;
        }

        $modules = $this->routeConfig->getModulesByFrontName('beehexa-mcp');
        $class = $modules === [] ? null : $this->actionList->get($modules[0], null, 'wellknown', $action);
        if ($class === null) {
            return null;
        }
        $request->setModuleName('beehexa-mcp')->setControllerName('wellknown')->setActionName($action);

        return $this->actionFactory->create($class);
    }
}
