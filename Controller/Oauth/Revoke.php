<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Controller\Oauth;

use Beehexa\McpServer\Model\Auth\TokenRepository;
use Beehexa\McpServer\Model\OAuth\GrantRepository;
use Beehexa\McpServer\Model\OAuth\RefreshTokenRepository;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultInterface;

/**
 * POST /beehexa-mcp/oauth/revoke (RFC 7009): token=<access or refresh token>. Revokes the whole
 * connection the token belongs to. Always 200 (unknown tokens included), as the RFC requires.
 */
class Revoke extends AbstractOAuth implements HttpPostActionInterface
{
    public function __construct(
        Context $context,
        private readonly TokenRepository $tokens,
        private readonly RefreshTokenRepository $refreshTokens,
        private readonly GrantRepository $grants
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        if (($denied = $this->requireIssuer()) !== null) {
            return $denied;
        }
        $raw = is_string($v = $this->request->getPost('token')) ? $v : '';
        $grantId = $this->refreshTokens->grantIdOf($raw) ?? $this->tokens->findActiveByRaw($raw)?->grantId;
        if ($grantId !== null) {
            $this->grants->revoke($grantId);
        }

        return $this->noCache($this->context->rawFactory->create()->setHttpResponseCode(200)->setContents(''));
    }
}
