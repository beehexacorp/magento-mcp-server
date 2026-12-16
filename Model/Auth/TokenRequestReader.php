<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Auth;

use Magento\Framework\App\RequestInterface;

/**
 * Admin "Create token" form → named arguments for TokenRepository::create().
 */
class TokenRequestReader
{
    /** Offered in the form; any other value is refused. */
    public const EXPIRY_CHOICES = [30, 90, 180, 365];

    public function __construct(private readonly TokenOptions $options)
    {
    }

    /**
     * @return array<string, mixed>
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function read(RequestInterface $request): array
    {
        $expires = (string)$request->getParam('expires_days', '');

        return [
            'name' => (string)$request->getParam('name', ''),
            'expiresInDays' => in_array((int)$expires, self::EXPIRY_CHOICES, true) ? (int)$expires : null,
            'allowedTools' => $this->options->tools((array)$request->getParam('tools', [])),
            'allowedWebsites' => $this->options->websites((array)$request->getParam('websites', [])),
            'allowPii' => (bool)$request->getParam('allow_pii', false),
            'rateLimit' => $this->options->rateLimit((string)$request->getParam('rate_limit', '')),
        ];
    }
}
