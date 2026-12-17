<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\ResourceModel;

use Beehexa\McpServer\Model\OAuth\GrantRepository;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

/**
 * Resource model of OAuth grants (for the Connections grid; rows are written by GrantRepository).
 */
class Grant extends AbstractDb
{
    protected function _construct(): void
    {
        $this->_init(GrantRepository::TABLE, 'grant_id');
    }
}
