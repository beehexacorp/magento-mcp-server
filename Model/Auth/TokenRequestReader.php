<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Auth;

use Beehexa\McpServer\Model\Config;
use Magento\Framework\App\RequestInterface;

/**
 * Admin "Create token" form → named arguments for TokenRepository::create().
 */
class TokenRequestReader
{
    /** Offered in the form (plus the configured default); any other value is refused. */
    public const EXPIRY_CHOICES = [30, 90, 180, 365];

    public function __construct(
        private readonly TokenOptions $options,
        private readonly Config $config
    ) {
    }

    /**
     * @return list<int> ascending, including the configured default when it is not a preset
     */
    public function expiryChoices(): array
    {
        $choices = self::EXPIRY_CHOICES;
        $default = $this->config->getDefaultTokenExpiryDays();
        if ($default > 0 && !in_array($default, $choices, true)) {
            $choices[] = $default;
            sort($choices);
        }

        return $choices;
    }

    public function defaultExpiryDays(): int
    {
        return $this->config->getDefaultTokenExpiryDays();
    }

    /**
     * @return array<string, mixed>
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function read(RequestInterface $request): array
    {
        $expires = trim((string)$request->getParam('expires_days', ''));
        // '' = the configured default, '0' = never, else one of the offered choices.
        $days = $expires === '' ? $this->defaultExpiryDays() : (in_array((int)$expires, $this->expiryChoices(), true) ? (int)$expires : 0);

        return [
            'name' => (string)$request->getParam('name', ''),
            'expiresInDays' => $days === 0 ? null : $days,
            'allowedTools' => $this->options->tools((array)$request->getParam('tools', [])),
            'allowedWebsites' => $this->options->websites((array)$request->getParam('websites', [])),
            'allowPii' => (bool)$request->getParam('allow_pii', false),
            'rateLimit' => $this->options->rateLimit((string)$request->getParam('rate_limit', '')),
            'ipAllowlist' => $this->options->ips((string)$request->getParam('ip_allowlist', '')),
        ];
    }
}
