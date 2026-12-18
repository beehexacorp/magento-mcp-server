<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Controller\Adminhtml\Oauth;

// phpcs:disable Magento2.Functions.DiscouragedFunction -- raw curl: we need the raw status line and headers of an unauthenticated probe without redirects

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
        $issuer = strtolower((string)preg_replace('~^(https?://[^/]+).*$~', '$1', $base));
        $ok = true;
        if (!str_starts_with($issuer, 'https://') && !preg_match('~^http://(localhost|127\.0\.0\.1)(:|$)~', $issuer)) {
            $ok = false;
            $this->messageManager->addErrorMessage(__('The secure base URL is %1: AI apps only connect to https stores.', $issuer));
        }
        // Health first: it tells which issuer the store builds for a request through the proxy/CDN.
        [$status, $body] = $this->fetch($issuer . Issuer::HEALTH_PATH);
        $json = json_decode($body, true);
        $seen = is_array($json) ? (string)($json['issuer'] ?? '') : '';
        if ($status !== 200 || $seen === '') {
            $ok = false;
            $this->messageManager->addErrorMessage(__('%1: HTTP %2 — not reachable through the public URL. Is the endpoint enabled and the store reachable from this server?', Issuer::HEALTH_PATH, $status));
        } elseif ($seen !== $issuer) {
            $ok = false;
            $this->messageManager->addErrorMessage($this->issuerMismatch($seen, $issuer));
        } else {
            $this->messageManager->addSuccessMessage(__('%1: OK (issuer = %2)', Issuer::HEALTH_PATH, $seen));
        }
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

    private function issuerMismatch(string $seen, string $expected): \Magento\Framework\Phrase
    {
        if (str_starts_with($seen, 'http://') && str_starts_with($expected, 'https://')
            && substr($seen, 7) === substr($expected, 8)) {
            return __(
                'The store builds http:// OAuth URLs (%1) although its base URL is https. The proxy terminates TLS: set '
                . 'Stores > Configuration > General > Web > Base URLs (Secure) > Offloader header to the header it sends '
                . '(usually X-Forwarded-Proto) and make sure the proxy sets that header.',
                $seen
            );
        }

        return __(
            'The store builds OAuth URLs for %1 but the base URL is %2. The proxy passes a different Host header: forward '
            . 'the public host (Host or X-Forwarded-Host) or fix the base URL.',
            $seen,
            $expected
        );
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
