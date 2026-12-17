<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Controller;

use Beehexa\McpServer\Controller\Router\WellKnown;
use Beehexa\McpServer\Model\Config;
use Magento\Framework\App\ActionFactory;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\Route\ConfigInterface as RouteConfig;
use Magento\Framework\App\Router\ActionList;
use Magento\Framework\App\Request\Http as HttpRequest;
use PHPUnit\Framework\TestCase;

class RouterWellKnownTest extends TestCase
{
    /**
     * @dataProvider paths
     */
    public function testMatch(string $path, bool $enabled, ?string $expectedAction): void
    {
        $config = $this->createMock(Config::class);
        $config->method('isOAuthEnabled')->willReturn($enabled);
        $factory = $this->createMock(ActionFactory::class);
        $factory->method('create')->with('Beehexa\\McpServer\\Controller\\Wellknown\\X')->willReturn($this->createMock(ActionInterface::class));
        $actionList = $this->createMock(ActionList::class);
        $actionList->method('get')->willReturnCallback(
            static fn ($module, $prefix, $controller, $action) => $controller === 'wellknown' && in_array($action, ['protectedresource', 'authorizationserver'], true)
                ? 'Beehexa\\McpServer\\Controller\\Wellknown\\X' : null
        );
        $routes = $this->createMock(RouteConfig::class);
        $routes->method('getModulesByFrontName')->with('beehexa-mcp')->willReturn(['Beehexa_McpServer']);
        $request = $this->createMock(HttpRequest::class);
        $request->method('getPathInfo')->willReturn($path);
        $request->method('setModuleName')->willReturnSelf();
        $request->method('setControllerName')->willReturnSelf();
        $request->expects($expectedAction === null ? $this->never() : $this->once())
            ->method('setActionName')->with($expectedAction ?? '')->willReturnSelf();

        $result = (new WellKnown($factory, $actionList, $routes, $config))->match($request);
        $this->assertSame($expectedAction !== null, $result !== null);
    }

    public static function paths(): array
    {
        return [
            'prm' => ['/.well-known/oauth-protected-resource', true, 'protectedresource'],
            'prm with mcp path' => ['/.well-known/oauth-protected-resource/beehexa-mcp/', true, 'protectedresource'],
            'as' => ['/.well-known/oauth-authorization-server', true, 'authorizationserver'],
            'oidc' => ['/.well-known/openid-configuration', true, 'authorizationserver'],
            'other well-known' => ['/.well-known/acme-challenge/x', true, null],
            'disabled' => ['/.well-known/oauth-authorization-server', false, null],
            'unrelated' => ['/beehexa-mcp', true, null],
        ];
    }
}
