<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Notification;

use Beehexa\McpServer\Model\Config;
use Beehexa\McpServer\Model\OAuth\Grant;
use Magento\AdminNotification\Model\InboxFactory;
use Magento\Framework\App\Area;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Notification\MessageInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Tells admins about events worth a look: a new AI connection, and a flood of failed logins on the
 * endpoint. Admin Notification inbox entries and optional e-mails. Never throws: a broken mail
 * server must not break a consent or a request.
 */
class Notifier
{
    public const TEMPLATE_CONNECTION = 'beehexa_mcp_connection_created';
    public const TEMPLATE_FAILED_LOGINS = 'beehexa_mcp_failed_logins';
    /** One flood alert per IP per this many seconds. */
    public const FLOOD_ALERT_INTERVAL = 3600;
    private const CACHE_PREFIX = 'BEEHEXA_MCP_FLOOD_ALERT_';

    public function __construct(
        private readonly Config $config,
        private readonly InboxFactory $inboxFactory,
        private readonly TransportBuilder $transportBuilder,
        private readonly StoreManagerInterface $storeManager,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param Grant $grant
     * @param string|null $ownerEmail e-mail of the admin who connected
     * @param string $adminUrl admin home URL for the e-mail ('' = none); the inbox entry carries no link because
     *                         admin links need a per-session secret key
     */
    public function connectionCreated(Grant $grant, ?string $ownerEmail, string $adminUrl): void
    {
        $title = sprintf('MCP Server: %s connected %s to this store', $grant->username, $grant->clientName);
        $description = sprintf(
            'Reads: %s. Websites: %s. Issued %s UTC. If this was not %s, revoke the connection under HexaSync > MCP Connections.',
            implode(', ', $grant->scopes) ?: '-',
            $grant->websiteCodes === null ? 'all' : (implode(', ', $grant->websiteCodes) ?: 'none'),
            $grant->createdAt,
            $grant->username
        );
        $this->inbox(MessageInterface::SEVERITY_NOTICE, $title, $description, '');

        $recipients = $this->config->getSecurityEmails();
        if ($this->config->isEmailOnConnectEnabled() && $ownerEmail !== null && $ownerEmail !== '') {
            $recipients[] = $ownerEmail;
        }
        $this->mail(self::TEMPLATE_CONNECTION, array_values(array_unique($recipients)), [
            'username' => $grant->username,
            'client_name' => $grant->clientName,
            'scopes' => implode(', ', $grant->scopes) ?: '-',
            'websites' => $grant->websiteCodes === null ? 'all' : (implode(', ', $grant->websiteCodes) ?: 'none'),
            'created_at' => $grant->createdAt . ' UTC',
            'connections_url' => $adminUrl,
        ]);
    }

    /**
     * Called whenever the failed-login limit refuses a request; alerts once per IP per hour.
     *
     * @param int $limit the configured failed logins per minute
     */
    public function failedLoginFlood(string $ip, int $limit): void
    {
        if (!$this->once(self::CACHE_PREFIX . sha1($ip), self::FLOOD_ALERT_INTERVAL)) {
            return;
        }
        $title = sprintf('MCP Server: repeated failed logins from %s', $ip);
        $description = sprintf(
            'More than %d requests with a wrong or missing token within a minute from %s (now answered 429). '
            . 'A leaked token being tried, a misconfigured client, or a scan. See HexaSync > MCP Audit Log.',
            $limit,
            $ip
        );
        $this->inbox(MessageInterface::SEVERITY_MAJOR, $title, $description, '');
        $this->mail(self::TEMPLATE_FAILED_LOGINS, $this->config->getSecurityEmails(), [
            'ip' => $ip,
            'limit' => (string)$limit,
            'time' => gmdate('Y-m-d H:i:s') . ' UTC',
        ]);
    }

    private function inbox(int $severity, string $title, string $description, string $url): void
    {
        if (!$this->config->isAdminInboxEnabled()) {
            return;
        }
        try {
            $this->inboxFactory->create()->add($severity, $title, $description, $url, true);
        } catch (\Throwable $e) {
            $this->logger->warning('Beehexa_McpServer: could not add admin notification', ['exception' => $e]);
        }
    }

    /**
     * @param string $template
     * @param list<string> $recipients
     * @param array<string, string> $vars
     */
    private function mail(string $template, array $recipients, array $vars): void
    {
        if ($recipients === []) {
            return;
        }
        try {
            $storeId = (int)$this->storeManager->getDefaultStoreView()?->getId();
            $transport = $this->transportBuilder
                ->setTemplateIdentifier($template)
                ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => $storeId])
                ->setTemplateVars($vars + ['store_name' => (string)$this->storeManager->getDefaultStoreView()?->getName()])
                ->setFromByScope('general', $storeId);
            foreach ($recipients as $recipient) {
                $transport->addTo($recipient);
            }
            $transport->getTransport()->sendMessage();
        } catch (\Throwable $e) {
            $this->logger->warning('Beehexa_McpServer: could not send notification e-mail', ['exception' => $e]);
        }
    }

    /** True the first time within $ttl seconds for this key. */
    private function once(string $key, int $ttl): bool
    {
        try {
            if ($this->cache->load($key)) {
                return false;
            }
            $this->cache->save('1', $key, [], $ttl);
        } catch (\Throwable) {
            return true; // no cache: better one alert too many than none
        }

        return true;
    }
}
