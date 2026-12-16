<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Controller\Adminhtml\Token;

use Beehexa\McpServer\Model\Auth\TokenRepository;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\NoSuchEntityException;

/**
 * POST id: revoke a token. It stops working immediately; the row stays for the audit trail.
 */
class Revoke extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Beehexa_McpServer::config';

    public function __construct(Context $context, private readonly TokenRepository $tokenRepository)
    {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $id = (int)$this->getRequest()->getParam('id');
        try {
            $name = $this->tokenRepository->getById($id)->name;
            if ($this->tokenRepository->revoke($id)) {
                $this->messageManager->addSuccessMessage(__('Token "%1" was revoked. It no longer works.', $name));
            } else {
                $this->messageManager->addNoticeMessage(__('Token "%1" was already revoked.', $name));
            }
        } catch (NoSuchEntityException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        }

        return $this->resultRedirectFactory->create()->setPath('beehexa_mcp/config/index');
    }
}
