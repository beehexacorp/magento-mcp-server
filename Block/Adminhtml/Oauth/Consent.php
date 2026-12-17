<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Block\Adminhtml\Oauth;

use Beehexa\McpServer\Model\Auth\TokenOptions;
use Beehexa\McpServer\Model\OAuth\AuthRequest;
use Beehexa\McpServer\Model\OAuth\Client;
use Beehexa\McpServer\Model\OAuth\Scope;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Backend\Model\Auth\Session as AdminSession;

/**
 * Data for the consent template.
 */
class Consent extends Template
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly TokenOptions $tokenOptions,
        private readonly AdminSession $adminSession,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getAuthRequest(): ?AuthRequest
    {
        return $this->getData('auth_request');
    }

    public function getClient(): ?Client
    {
        return $this->getData('client');
    }

    /**
     * @return list<string> data scopes the person may grant (offline_access excluded)
     */
    public function getOfferedScopes(): array
    {
        return array_values(array_filter((array)$this->getData('offered_scopes'), static fn ($s) => $s !== Scope::OFFLINE_ACCESS));
    }

    /**
     * @return list<string> scopes the app asked for that this person cannot grant
     */
    public function getNotAllowedScopes(): array
    {
        return array_values(array_filter((array)$this->getData('not_allowed_scopes'), static fn ($s) => $s !== Scope::OFFLINE_ACCESS));
    }

    public function isOfflineRequested(): bool
    {
        return in_array(Scope::OFFLINE_ACCESS, (array)$this->getData('offered_scopes'), true);
    }

    public function getScopeLabel(string $scope): string
    {
        return Scope::label($scope);
    }

    /**
     * @return array<string, string> website code => name
     */
    public function getWebsiteOptions(): array
    {
        return $this->tokenOptions->websiteOptions();
    }

    /** False when the request was not started in this browser (a pasted link, or the admin on another domain). */
    public function isStartedHere(): bool
    {
        return (bool)$this->getData('started_here');
    }

    /** When the request was started, in the admin's timezone. */
    public function getStartedAt(): string
    {
        $utc = (string)$this->getAuthRequest()?->createdAt;

        return $utc === '' ? '' : $this->_localeDate->formatDateTime(new \DateTime($utc, new \DateTimeZone('UTC')), \IntlDateFormatter::MEDIUM, \IntlDateFormatter::SHORT);
    }

    public function getUsername(): string
    {
        return (string)$this->adminSession->getUser()?->getUserName();
    }

    /** Host of the app's callback, so the person can see where they will be sent. */
    public function getRedirectHost(): string
    {
        return (string)parse_url((string)$this->getAuthRequest()?->redirectUri, PHP_URL_HOST);
    }

    public function getPostUrl(): string
    {
        return $this->getUrl('beehexa_mcp/oauth/consent', ['request' => $this->getAuthRequest()?->id, '_nosecret' => true]);
    }
}
