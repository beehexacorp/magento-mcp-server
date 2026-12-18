<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Setup;

use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Framework\Setup\UninstallInterface;

/**
 * bin/magento module:uninstall Beehexa_McpServer: drops the module's tables and configuration.
 *
 * Tokens, connections and the audit log are gone afterwards; export the audit log first if it is needed.
 */
class Uninstall implements UninstallInterface
{
    public const TABLES = [
        'beehexa_mcp_oauth_refresh',
        'beehexa_mcp_oauth_request',
        'beehexa_mcp_oauth_grant',
        'beehexa_mcp_oauth_client',
        'beehexa_mcp_audit_log',
        'beehexa_mcp_token',
    ];

    /**
     * @param SchemaSetupInterface $setup
     * @param ModuleContextInterface $context
     * @return void
     */
    public function uninstall(SchemaSetupInterface $setup, ModuleContextInterface $context): void
    {
        $setup->startSetup();
        $connection = $setup->getConnection();
        foreach (self::TABLES as $table) {
            $connection->dropTable($setup->getTable($table));
        }
        $connection->delete($setup->getTable('core_config_data'), ['path LIKE ?' => 'beehexa_mcp/%']);
        $connection->delete($setup->getTable('cron_schedule'), ['job_code LIKE ?' => 'beehexa_mcp_%']);
        $setup->endSetup();
    }
}
