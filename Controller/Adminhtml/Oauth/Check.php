<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Controller\Adminhtml\Oauth;

use Beehexa\McpServer\Model\Config;
use Beehexa\McpServer\Model\OAuth\Issuer;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * "Check connector setup": fetches this store's own discovery URLs over the public base URL and
 * reports what a connector would see (catches web servers that swallow /.well-known/).
 */
class Check extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Beehexa_McpServer::config';
    private const TIMEOUT = 10;

    public function __construct(
        Context $context,
        private readonly Config $config,
        private readonly StoreManagerInterface $storeManager
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $redirect = $this->resultRedirectFactory->create()->setPath('beehexa_mcp/config/index');
        if (!$this->config->isOAuthEnabled()) {
            $this->messageManager->addErrorMessage(__('Connectors are disabled (Configuration > MCP Server > Connectors), or the endpoint is off.'));

            return $redirect;
        }
        $base = rtrim((string)$this->storeManager->getDefaultStoreView()?->getBaseUrl(UrlInterface::URL_TYPE_LINK, true), '/');
        $issuer = (string)preg_replace('~^(https?://[^/]+).*$~', '$1', $base);
        $ok = true;
        foreach ([
            Issuer::PRM_PATH . Issuer::MCP_PATH => 'resource',
            Issuer::AS_METADATA_PATH => 'issuer',
        ] as $path => $field) {
            [$status, $body] = $this->fetch($issuer . $path);
            $json = json_decode($body, true);
            if ($status === 200 && is_array($json) && !empty($json[$field])) {
                $this->messageManager->addSuccessMessage(__('%1: OK (%2 = %3)', $path, $field, (string)$json[$field]));
            } else {
                $ok = false;
                $this->messageManager->addErrorMessage(__(
                    '%1: HTTP %2 — not the expected JSON. If the web server handles /.well-known/ itself (e.g. for certificates), pass these paths to Magento.',
                    $path,
                    $status
                ));
            }
        }
        [$status, , $headers] = $this->fetch($issuer . Issuer::MCP_PATH, 'POST');
        if ($status === 401 && str_contains($headers, 'resource_metadata=')) {
            $this->messageManager->addSuccessMessage(__('%1: 401 with resource_metadata challenge, as connectors expect.', Issuer::MCP_PATH));
        } else {
            $ok = false;
            $this->messageManager->addErrorMessage(__('%1 without a token: HTTP %2, challenge missing. Is a CDN/WAF altering responses?', Issuer::MCP_PATH, $status));
        }
        if ($ok) {
            $this->messageManager->addSuccessMessage(__('Connector setup looks right for %1. Add "%2" as a custom connector in the AI app.', $issuer, $issuer . Issuer::MCP_PATH));
        }

        return $redirect;
    }

    /**
     * @return array{0: int, 1: string, 2: string} status, body, raw headers
     */
    private function fetch(string $url, string $method = 'GET'): array
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'User-Agent: beehexa-magento-mcp-check'],
            CURLOPT_POSTFIELDS => $method === 'POST' ? '{"jsonrpc":"2.0","id":1,"method":"ping"}' : null,
        ]);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        if (!is_string($raw)) {
            return [0, '', ''];
        }

        return [$status, substr($raw, $headerSize), substr($raw, 0, $headerSize)];
    }
}
