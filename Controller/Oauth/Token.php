<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Controller\Oauth;

use Beehexa\McpServer\Model\Http\RateLimiter;
use Beehexa\McpServer\Model\OAuth\AuthRequestRepository;
use Beehexa\McpServer\Model\OAuth\ClientRepository;
use Beehexa\McpServer\Model\OAuth\GrantRepository;
use Beehexa\McpServer\Model\OAuth\Issuer;
use Beehexa\McpServer\Model\OAuth\Pkce;
use Beehexa\McpServer\Model\OAuth\RefreshTokenRepository;
use Beehexa\McpServer\Model\OAuth\TokenIssuer;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;

/**
 * POST /beehexa-mcp/oauth/token (application/x-www-form-urlencoded):
 *   grant_type=authorization_code  code, code_verifier, redirect_uri, client_id[, resource]
 *   grant_type=refresh_token       refresh_token, client_id
 */
class Token extends AbstractOAuth implements HttpPostActionInterface
{
    private const PER_MINUTE = 60;

    public function __construct(
        Context $context,
        private readonly AuthRequestRepository $requests,
        private readonly ClientRepository $clients,
        private readonly GrantRepository $grants,
        private readonly RefreshTokenRepository $refreshTokens,
        private readonly TokenIssuer $tokenIssuer,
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
        $ip = (string)$this->remoteAddress->getRemoteAddress() ?: 'unknown';
        if ($this->rateLimiter->hit('oauth_token:' . $ip, self::PER_MINUTE) > 0) {
            return $this->oauthError(429, 'invalid_request', 'Too many token requests; retry later.');
        }
        $p = fn (string $name): string => is_string($v = $this->request->getPost($name)) ? $v : '';

        return match ($p('grant_type')) {
            'authorization_code' => $this->authorizationCode($p),
            'refresh_token' => $this->refreshToken($p),
            default => $this->oauthError(400, 'unsupported_grant_type', 'grant_type must be authorization_code or refresh_token.'),
        };
    }

    /**
     * @param callable(string): string $p
     */
    private function authorizationCode(callable $p): Json
    {
        $request = $this->requests->redeemCode($p('code'));
        if ($request === null || $request->grantId === null) {
            return $this->oauthError(400, 'invalid_grant', 'The authorization code is invalid, expired or already used.');
        }
        $grant = $this->grants->get($request->grantId);
        // Any mismatch after the code was spent: burn the grant (RFC 6749 §4.1.2: codes are single use).
        if ($grant === null || $grant->isRevoked()
            || $request->clientId !== $p('client_id')
            || $request->redirectUri !== $p('redirect_uri')
            || $request->issuer !== $this->issuerUrl
            || ($p('resource') !== '' && $p('resource') !== Issuer::resource((string)$this->issuerUrl))
            || !Pkce::verify($p('code_verifier'), $request->codeChallenge)) {
            if ($grant !== null) {
                $this->grants->revoke($grant->id);
            }

            return $this->oauthError(400, 'invalid_grant', 'client_id, redirect_uri, resource or code_verifier does not match the authorization request.');
        }

        return $this->respond($grant);
    }

    /**
     * @param callable(string): string $p
     */
    private function refreshToken(callable $p): Json
    {
        [$outcome, $grantId] = $this->refreshTokens->consume($p('refresh_token'));
        if ($outcome === 'reused' && $grantId !== null) {
            // A rotated-away token came back: assume it leaked and cut the whole connection.
            $this->grants->revoke($grantId);
            $this->context->logger->warning('Beehexa_McpServer: refresh token reuse detected, grant revoked', ['grant_id' => $grantId]);
        }
        $grant = $outcome === 'ok' && $grantId !== null ? $this->grants->get($grantId) : null;
        if ($grant === null || $grant->isRevoked() || $grant->clientId !== $p('client_id') || $grant->issuer !== $this->issuerUrl) {
            return $this->oauthError(400, 'invalid_grant', 'The refresh token is invalid, expired or revoked.');
        }
        // Rotation: the old refresh token was consumed above; previous access tokens end too.
        $this->tokenIssuer->revokeAccessTokens($grant->id);

        return $this->respond($grant);
    }

    private function respond(\Beehexa\McpServer\Model\OAuth\Grant $grant): Json
    {
        $response = $this->tokenIssuer->issue($grant);
        if ($response === null) {
            $this->grants->revoke($grant->id);

            return $this->oauthError(400, 'invalid_grant', 'This admin account can no longer connect apps.');
        }
        $this->grants->touch($grant);
        if (($client = $this->clients->find($grant->clientId)) !== null) {
            $this->clients->touch($client);
        }

        return $this->json(200, $response);
    }
}
