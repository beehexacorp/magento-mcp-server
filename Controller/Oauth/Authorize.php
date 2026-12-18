<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Controller\Oauth;

use Beehexa\McpServer\Model\Http\RateLimiter;
use Beehexa\McpServer\Model\OAuth\AppMatcher;
use Beehexa\McpServer\Model\OAuth\AuthRequestRepository;
use Beehexa\McpServer\Model\OAuth\CimdException;
use Beehexa\McpServer\Model\OAuth\CimdResolver;
use Beehexa\McpServer\Model\OAuth\Client;
use Beehexa\McpServer\Model\OAuth\ClientRepository;
use Beehexa\McpServer\Model\OAuth\Issuer;
use Beehexa\McpServer\Model\OAuth\Metadata;
use Beehexa\McpServer\Model\OAuth\Pkce;
use Beehexa\McpServer\Model\OAuth\Scope;
use Magento\Backend\Model\UrlInterface as BackendUrl;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;

/**
 * GET /beehexa-mcp/oauth/authorize — validates the request, stores it, and sends the browser to the
 * admin consent page (which makes the person log in with their Magento admin account).
 *
 * Errors before the client and redirect_uri are trusted are shown as a plain page (never redirected
 * to an unverified URL); afterwards they go back to the client with error, state and iss.
 */
class Authorize extends AbstractOAuth implements HttpGetActionInterface
{
    private const MAX_STATE = 1024;
    private const PER_MINUTE = 20;
    /** Ties the consent page to the browser that started here (cookie; see Consent). */
    public const BROWSER_COOKIE = 'bhx_mcp_oauth';

    public function __construct(
        Context $context,
        private readonly ClientRepository $clients,
        private readonly CimdResolver $cimd,
        private readonly AppMatcher $appMatcher,
        private readonly Metadata $metadata,
        private readonly AuthRequestRepository $requests,
        private readonly BackendUrl $backendUrl,
        private readonly RateLimiter $rateLimiter,
        private readonly RemoteAddress $remoteAddress
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        if (($denied = $this->requireIssuer()) !== null) {
            return $denied;
        }
        $issuer = (string)$this->issuerUrl;
        $ip = (string)$this->remoteAddress->getRemoteAddress() ?: 'unknown';
        if ($this->rateLimiter->hit('oauth_authorize:' . $ip, self::PER_MINUTE) > 0) {
            return $this->errorPage('Too many connection attempts; retry in a minute.');
        }
        $p = fn (string $name): ?string => is_string($v = $this->request->getParam($name)) && $v !== '' ? $v : null;

        // 1. Client and redirect URI: must be right before anything is sent back to them.
        $client = $this->client((string)$p('client_id'));
        if ($client === null) {
            return $this->errorPage('Unknown client.');
        }
        if (!$this->appMatcher->isAllowed($client->app)) {
            return $this->errorPage('This store does not allow that application to connect.');
        }
        $redirectUri = $p('redirect_uri') ?? (count($client->redirectUris) === 1 ? $client->redirectUris[0] : null);
        if ($redirectUri === null || !$client->acceptsRedirectUri($redirectUri)) {
            return $this->errorPage('redirect_uri is missing or not registered for this client.');
        }
        $state = $p('state');
        if ($state !== null && strlen($state) > self::MAX_STATE) {
            return $this->errorPage('state is too long.');
        }

        // 2. Everything else goes back to the client.
        if ($p('response_type') !== 'code') {
            return $this->redirectError($redirectUri, $state, $issuer, 'unsupported_response_type', 'response_type must be "code".');
        }
        $challenge = $p('code_challenge');
        if ($challenge === null || !Pkce::isValidChallenge($challenge) || ($p('code_challenge_method') ?? 'S256') !== 'S256') {
            return $this->redirectError($redirectUri, $state, $issuer, 'invalid_request', 'PKCE with code_challenge_method=S256 is required.');
        }
        $resource = $p('resource');
        if ($resource !== null && $resource !== Issuer::resource($issuer)) {
            return $this->redirectError($redirectUri, $state, $issuer, 'invalid_target', 'resource must be ' . Issuer::resource($issuer) . '.');
        }
        [$scopes, $unknown] = Scope::parse((string)$p('scope'));
        $supported = $this->metadata->scopesSupported();
        $scopes = array_values(array_filter($scopes, static fn (string $s): bool => in_array($s, $supported, true)));
        if ($unknown !== [] || array_diff(Scope::parse((string)$p('scope'))[0], $supported) !== []) {
            return $this->redirectError($redirectUri, $state, $issuer, 'invalid_scope', 'Supported scopes: ' . implode(' ', $supported) . '.');
        }
        if ($scopes === []) {
            $scopes = $supported; // nothing asked = everything offered; the person trims at consent
        }

        $browserSecret = bin2hex(random_bytes(16));
        $request = $this->requests->create($issuer, $client, $redirectUri, $scopes, $state, $challenge, $browserSecret);
        $this->clients->touch($client);

        $consent = $this->backendUrl->getUrl('beehexa_mcp/oauth/consent', ['request' => $request->id, '_nosecret' => true]);
        $result = $this->context->rawFactory->create()->setHttpResponseCode(302)->setHeader('Location', $consent, true)->setContents('');
        // Same-site cookie on the store host: the consent page checks it to tell "I started this" from a pasted link.
        $result->setHeader('Set-Cookie', sprintf(
            '%s=%s; Path=/; Max-Age=%d; HttpOnly; SameSite=Lax%s',
            self::BROWSER_COOKIE,
            $request->id . '.' . $browserSecret,
            AuthRequestRepository::REQUEST_TTL,
            str_starts_with($issuer, 'https://') ? '; Secure' : ''
        ), true);

        return $this->noCache($result);
    }

    private function client(string $clientId): ?Client
    {
        if ($clientId === '') {
            return null;
        }
        if (CimdResolver::looksLikeUrl($clientId)) {
            // Only fetch documents that could be accepted: Claude Code's, or any when the store allows other apps.
            if ($clientId !== AppMatcher::CLAUDE_CODE_CIMD && !$this->appMatcher->isAllowed(AppMatcher::OTHER)) {
                return null;
            }
            try {
                $client = $this->cimd->resolve($clientId);
            } catch (CimdException $e) {
                $this->context->logger->notice('Beehexa_McpServer: CIMD client refused', ['client_id' => $clientId, 'reason' => $e->getMessage()]);

                return null;
            }
            $this->clients->save($client); // remembered for the token endpoint and the connections page

            return $client;
        }

        return $this->clients->find($clientId);
    }

    private function redirectError(string $redirectUri, ?string $state, string $issuer, string $error, string $description): Raw
    {
        $params = ['error' => $error, 'error_description' => $description, 'iss' => $issuer];
        if ($state !== null) {
            $params['state'] = $state;
        }

        return $this->noCache($this->context->rawFactory->create()->setHttpResponseCode(302)
            ->setHeader('Location', self::withQuery($redirectUri, $params), true)->setContents(''));
    }

    private function errorPage(string $message): Raw
    {
        $html = '<!doctype html><meta charset="utf-8"><title>Cannot connect</title>'
            . '<p style="font-family:sans-serif;margin:3em">' . $this->context->escaper->escapeHtml($message) . '</p>';

        return $this->noCache($this->context->rawFactory->create()->setHttpResponseCode(400)
            ->setHeader('Content-Type', 'text/html; charset=utf-8', true)->setContents($html));
    }

    /**
     * @param array<string, string> $params
     */
    public static function withQuery(string $uri, array $params): string
    {
        return $uri . (str_contains($uri, '?') ? '&' : '?') . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }
}
