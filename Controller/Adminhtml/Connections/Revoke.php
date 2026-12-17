<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Controller\Adminhtml\Connections;

use Beehexa\McpServer\Model\OAuth\GrantRepository;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;

/**
 * POST id: revoke a connection (its access and refresh tokens die at once).
 */
class Revoke extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Beehexa_McpServer::connections';

    public function __construct(Context $context, private readonly GrantRepository $grants)
    {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $id = (int)$this->getRequest()->getParam('id');
        $grant = $this->grants->get($id);
        if ($grant === null) {
            $this->messageManager->addErrorMessage(__('Connection #%1 does not exist.', $id));
        } elseif ($this->grants->revoke($id)) {
            $this->messageManager->addSuccessMessage(__('Connection of %1 for %2 was revoked.', $grant->username, $grant->clientName));
        } else {
            $this->messageManager->addNoticeMessage(__('That connection was already revoked.'));
        }

        return $this->resultRedirectFactory->create()->setPath('beehexa_mcp/connections/index');
    }
}
