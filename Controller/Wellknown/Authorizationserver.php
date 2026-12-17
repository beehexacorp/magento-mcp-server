<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Controller\Wellknown;

/**
 * /.well-known/oauth-authorization-server and /.well-known/openid-configuration (RFC 8414).
 */
class Authorizationserver extends AbstractDiscovery
{
    protected function document(string $issuer): array
    {
        return $this->metadata->authorizationServer($issuer);
    }
}
