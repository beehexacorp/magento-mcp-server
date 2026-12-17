<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Controller\Wellknown;

/**
 * /.well-known/oauth-protected-resource[/beehexa-mcp] (RFC 9728).
 */
class Protectedresource extends AbstractDiscovery
{
    protected function document(string $issuer): array
    {
        return $this->metadata->protectedResource($issuer);
    }
}
