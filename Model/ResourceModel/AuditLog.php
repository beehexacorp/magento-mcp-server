<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\ResourceModel;

use Beehexa\McpServer\Model\Audit\AuditLogger;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

/**
 * Resource model of the audit log (used by the admin grid; rows are written by AuditLogger).
 */
class AuditLog extends AbstractDb
{
    protected function _construct(): void
    {
        $this->_init(AuditLogger::TABLE, 'log_id');
    }
}
