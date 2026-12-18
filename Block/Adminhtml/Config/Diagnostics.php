<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Block\Adminhtml\Config;

use Beehexa\McpServer\Model\Config;
use Beehexa\McpServer\Model\OAuth\Issuer;
use Beehexa\McpServer\Setup\Uninstall;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\PackageInfo;
use Magento\Framework\UrlInterface;

/**
 * "Diagnostics" on HexaSync > MCP Server: the facts support asks for first, each with a verdict.
 */
class Diagnostics extends Template
{
    public const STATUS_OK = 'ok';
    public const STATUS_WARN = 'warn';
    public const STATUS_INFO = 'info';

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly Config $config,
        private readonly ProductMetadataInterface $productMetadata,
        private readonly PackageInfo $packageInfo,
        private readonly ResourceConnection $resource,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return list<array{label: string, value: string, status: string, note: string}>
     */
    public function getRows(): array
    {
        $rows = [];
        $rows[] = $this->row(
            (string)__('Module'),
            'Beehexa_McpServer ' . ($this->packageInfo->getVersion('Beehexa_McpServer') ?: 'dev'),
            self::STATUS_INFO
        );
        $rows[] = $this->row(
            (string)__('Platform'),
            sprintf('%s %s %s / PHP %s', $this->productMetadata->getName(), $this->productMetadata->getEdition(), $this->productMetadata->getVersion(), PHP_VERSION),
            self::STATUS_INFO
        );

        $base = rtrim((string)$this->_storeManager->getDefaultStoreView()?->getBaseUrl(UrlInterface::URL_TYPE_LINK, true), '/');
        $https = str_starts_with($base, 'https://');
        $rows[] = $this->row(
            (string)__('Endpoint'),
            $this->config->isEnabled() ? $base . Issuer::MCP_PATH : (string)__('disabled'),
            $this->config->isEnabled() ? ($https ? self::STATUS_OK : self::STATUS_WARN) : self::STATUS_WARN,
            $this->config->isEnabled() ? ($https ? '' : (string)__('Not https: AI apps only connect to https stores.')) : (string)__('Enable it under Configuration > MCP Server > General.')
        );
        $rows[] = $this->row(
            (string)__('Health check URL'),
            $base . Issuer::HEALTH_PATH,
            self::STATUS_INFO,
            (string)__('Point an uptime monitor here (200 = ok, 404 = endpoint disabled).')
        );

        $offloader = (string)$this->_scopeConfig->getValue('web/secure/offloader_header');
        $rows[] = $this->row(
            (string)__('SSL offloader header'),
            $offloader !== '' ? $offloader : (string)__('not set'),
            self::STATUS_INFO,
            (string)__('Needed when a proxy or CDN terminates TLS; "Check connector setup" tells if it is wrong.')
        );

        $rows[] = $this->row(
            (string)__('Connectors'),
            $this->config->isOAuthEnabled() ? (string)__('enabled') : (string)__('disabled'),
            self::STATUS_INFO,
            $this->config->isOAuthEnabled() ? (string)__('Apps: %1', implode(', ', $this->config->getOAuthApps())) : ''
        );

        $mailOff = $this->_scopeConfig->isSetFlag('system/smtp/disable');
        $rows[] = $this->row(
            (string)__('E-mail sending'),
            $mailOff ? (string)__('disabled in Magento') : (string)__('enabled'),
            $mailOff ? self::STATUS_WARN : self::STATUS_OK,
            $mailOff ? (string)__('Notification e-mails cannot be sent (Configuration > Advanced > System > Mail Sending Settings).') : ''
        );

        foreach (['beehexa_mcp_audit_cleanup', 'beehexa_mcp_oauth_client_cleanup'] as $job) {
            $last = $this->lastCronRun($job);
            $stale = $last === null || strtotime($last . ' UTC') < time() - 2 * 86400;
            $rows[] = $this->row(
                (string)__('Cron %1', $job),
                $last === null ? (string)__('never ran') : $last . ' UTC',
                $stale ? self::STATUS_WARN : self::STATUS_OK,
                $stale ? (string)__('Runs nightly; no run in two days means Magento cron is not running.') : ''
            );
        }

        [$count, $newest] = $this->auditStats();
        $rows[] = $this->row(
            (string)__('Audit log'),
            $this->config->isAuditEnabled() ? (string)__('%1 rows, newest %2', $count, $newest ?? (string)__('none')) : (string)__('disabled'),
            self::STATUS_INFO,
            (string)__('Kept %1 days.', $this->config->getAuditRetentionDays() ?: '∞')
        );
        $rows[] = $this->row(
            (string)__('Tables'),
            (string)count(Uninstall::TABLES),
            self::STATUS_INFO,
            implode(', ', Uninstall::TABLES)
        );

        return $rows;
    }

    /**
     * @return array{label: string, value: string, status: string, note: string}
     */
    private function row(string $label, string $value, string $status, string $note = ''): array
    {
        return ['label' => $label, 'value' => $value, 'status' => $status, 'note' => $note];
    }

    private function lastCronRun(string $jobCode): ?string
    {
        try {
            $conn = $this->resource->getConnection();
            $value = $conn->fetchOne(
                $conn->select()->from($this->resource->getTableName('cron_schedule'), 'MAX(finished_at)')
                    ->where('job_code = ?', $jobCode)->where('status = ?', 'success')
            );
        } catch (\Throwable) {
            return null;
        }

        return $value ? (string)$value : null;
    }

    /**
     * @return array{0: int, 1: string|null}
     */
    private function auditStats(): array
    {
        try {
            $conn = $this->resource->getConnection();
            $table = $this->resource->getTableName('beehexa_mcp_audit_log');
            $count = (int)$conn->fetchOne($conn->select()->from($table, 'COUNT(*)'));
            $newest = $conn->fetchOne($conn->select()->from($table, 'MAX(created_at)'));
        } catch (\Throwable) {
            return [0, null];
        }

        return [$count, $newest ? (string)$newest . ' UTC' : null];
    }
}
