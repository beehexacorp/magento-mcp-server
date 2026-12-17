<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Http;

use Beehexa\McpServer\Model\Mcp\AllowedHostsProvider;
use Magento\Framework\App\Request\Http as HttpRequest;

/**
 * The public host a request was made to.
 *
 * Behind a reverse proxy the Host header may carry the upstream's internal name while the public
 * host travels in X-Forwarded-Host. If the Host header is not a store host but the (first)
 * forwarded host is, the forwarded one is used.
 */
class RequestHost
{
    public function __construct(private readonly AllowedHostsProvider $allowedHosts)
    {
    }

    /** Host (with port if any) as sent, preferring a store host; null when there is none at all. */
    public function effective(HttpRequest $request): ?string
    {
        $host = (string)$request->getHeader('Host');
        if ($host !== '' && $this->allowedHosts->isAllowed($host)) {
            return $host;
        }

        $forwarded = trim(explode(',', (string)$request->getHeader('X-Forwarded-Host'))[0]);
        if ($forwarded !== '' && $this->allowedHosts->isAllowed($forwarded)) {
            return $forwarded;
        }

        return $host !== '' ? $host : null;
    }

    /** A store host (Host or X-Forwarded-Host), or null when the request came for an unknown host. */
    public function storeHost(HttpRequest $request): ?string
    {
        $host = $this->effective($request);

        return $host !== null && $this->allowedHosts->isAllowed($host) ? $host : null;
    }

    /** Scheme the client used, honouring X-Forwarded-Proto behind a proxy. */
    public function scheme(HttpRequest $request): string
    {
        $forwarded = strtolower(trim(explode(',', (string)$request->getHeader('X-Forwarded-Proto'))[0]));
        if ($forwarded === 'https' || $forwarded === 'http') {
            return $forwarded;
        }

        return $request->isSecure() ? 'https' : 'http';
    }
}
