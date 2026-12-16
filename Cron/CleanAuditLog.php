<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Cron;

use Beehexa\McpServer\Model\Audit\AuditLogger;
use Beehexa\McpServer\Model\Config;
use Magento\Framework\App\ResourceConnection;

/**
 * Deletes audit rows older than the configured retention, in batches (short locks on big tables).
 */
class CleanAuditLog
{
    private const BATCH = 10000;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Config $config
    ) {
    }

    /**
     * @return int rows deleted
     */
    public function execute(): int
    {
        $days = $this->config->getAuditRetentionDays();
        if ($days === 0) {
            return 0;
        }
        $conn = $this->resource->getConnection();
        $table = $this->resource->getTableName(AuditLogger::TABLE);
        $cutoff = gmdate('Y-m-d H:i:s', time() - $days * 86400);

        $total = 0;
        do {
            $deleted = (int)$conn->query(
                sprintf('DELETE FROM %s WHERE created_at < ? LIMIT %d', $conn->quoteIdentifier($table), self::BATCH),
                [$cutoff]
            )->rowCount();
            $total += $deleted;
        } while ($deleted === self::BATCH);

        return $total;
    }
}
