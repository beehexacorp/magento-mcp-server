<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Controller\Adminhtml\Token;

use Beehexa\McpServer\Controller\Adminhtml\Config\Index as ConfigPage;
use Beehexa\McpServer\Model\Auth\IssuedTokenHolder;
use Beehexa\McpServer\Model\Auth\TokenManager;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;

/**
 * POST: issue a new token (the old one stops working) and render the MCP Server
 * page with the raw token, shown this once. Form key is validated by the backend
 * request validator.
 */
class Regenerate extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Beehexa_McpServer::config';

    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory,
        private readonly TokenManager $tokenManager,
        private readonly IssuedTokenHolder $issuedTokenHolder
    ) {
        parent::__construct($context);
    }

    public function execute(): Page
    {
        $hadToken = $this->tokenManager->hasToken();
        $this->issuedTokenHolder->set($this->tokenManager->generate());

        $this->messageManager->addWarningMessage(
            $hadToken
                ? __('A new token was generated. The previous token no longer works; update every connected agent.')
                : __('A token was generated.')
        );

        $page = ConfigPage::preparePage($this->pageFactory->create());
        // Never cache the page that carries the raw token.
        $page->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0', true);

        return $page;
    }
}
