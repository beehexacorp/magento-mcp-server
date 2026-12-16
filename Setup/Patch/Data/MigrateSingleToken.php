<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Setup\Patch\Data;

use Beehexa\McpServer\Model\Auth\TokenRepository;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Moves the single pre-0.1.0 token (a hash in core_config_data, or locked in app/etc/env.php/config.php) into
 * beehexa_mcp_token, so agents already connected keep working. It keeps PII access: before, the global switch
 * alone decided. A locked copy left in env.php/config.php is no longer read and can be deleted.
 */
class MigrateSingleToken implements DataPatchInterface
{
    public const LEGACY_PATH = 'beehexa_mcp/auth/token_hash';
    public const MIGRATED_NAME = 'Default (migrated)';

    public function __construct(
        private readonly ModuleDataSetupInterface $setup,
        private readonly DeploymentConfig $deploymentConfig
    ) {
    }

    public function apply(): self
    {
        $conn = $this->setup->getConnection();
        $configTable = $this->setup->getTable('core_config_data');
        $tokenTable = $this->setup->getTable(TokenRepository::TABLE);

        $hash = $conn->fetchOne(
            $conn->select()->from($configTable, 'value')
                ->where('path = ?', self::LEGACY_PATH)
                ->where('scope = ?', 'default')
                ->where('scope_id = ?', 0)
        );

        if (!is_string($hash) || $hash === '') {
            // Set with config:set --lock-env / --lock-config: the value lives in app/etc/env.php or config.php.
            $hash = $this->deploymentConfig->get('system/default/' . self::LEGACY_PATH);
        }

        if (is_string($hash) && str_starts_with($hash, 'sha256:')) {
            $exists = $conn->fetchOne($conn->select()->from($tokenTable, 'token_id')->where('token_hash = ?', $hash));
            if (!$exists) {
                $conn->insert($tokenTable, [
                    'name' => self::MIGRATED_NAME,
                    'token_hash' => $hash,
                    'token_hint' => '',
                    'created_at' => gmdate('Y-m-d H:i:s'),
                    'allow_pii' => 1,
                ]);
            }
        }
        $conn->delete($configTable, ['path = ?' => self::LEGACY_PATH]);

        return $this;
    }

    public static function getDependencies(): array
    {
        return [];
    }

    public function getAliases(): array
    {
        return [];
    }
}
