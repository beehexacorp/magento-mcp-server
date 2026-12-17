<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Controller\Oauth;

use Beehexa\McpServer\Model\Http\RateLimiter;
use Beehexa\McpServer\Model\OAuth\ClientRegistration;
use Beehexa\McpServer\Model\OAuth\RegistrationException;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;

/**
 * POST /beehexa-mcp/oauth/register — dynamic client registration (RFC 7591), JSON in, JSON out.
 */
class Register extends AbstractOAuth implements HttpPostActionInterface
{
    private const MAX_BODY = 16384;
    private const PER_MINUTE = 10;

    public function __construct(
        Context $context,
        private readonly ClientRegistration $registration,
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
        if ($this->rateLimiter->hit('oauth_register:' . $ip, self::PER_MINUTE) > 0) {
            return $this->oauthError(429, 'invalid_request', 'Too many registrations; retry later.');
        }

        $body = (string)$this->request->getContent();
        $decoded = strlen($body) <= self::MAX_BODY ? json_decode($body, true) : null;
        if (!is_array($decoded)) {
            return $this->oauthError(400, 'invalid_client_metadata', 'Request body must be a JSON object.');
        }

        try {
            $response = $this->registration->register($decoded);
        } catch (RegistrationException $e) {
            return $this->oauthError(400, $e->error, $e->getMessage());
        }

        return $this->json(201, $response);
    }
}
