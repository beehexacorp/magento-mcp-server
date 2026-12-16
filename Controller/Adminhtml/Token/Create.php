<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Controller\Adminhtml\Token;

use Beehexa\McpServer\Controller\Adminhtml\Config\Index as ConfigPage;
use Beehexa\McpServer\Model\Auth\IssuedTokenHolder;
use Beehexa\McpServer\Model\Auth\TokenRepository;
use Beehexa\McpServer\Model\Auth\TokenRequestReader;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Result\PageFactory;

/**
 * POST: issue a new token and render the MCP Server page with the raw token, shown this once.
 * Form key is validated by the backend request validator.
 */
class Create extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Beehexa_McpServer::config';

    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory,
        private readonly TokenRepository $tokenRepository,
        private readonly TokenRequestReader $requestReader,
        private readonly IssuedTokenHolder $issuedTokenHolder
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        try {
            [$token, $raw] = $this->tokenRepository->create(...$this->requestReader->read($this->getRequest()));
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());

            return $this->resultRedirectFactory->create()->setPath('beehexa_mcp/config/index');
        }
        $this->issuedTokenHolder->set($raw);
        $this->messageManager->addSuccessMessage(__('Token "%1" was created.', $token->name));

        $page = ConfigPage::preparePage($this->pageFactory->create());
        // Never cache the page that carries the raw token.
        $page->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0', true);

        return $page;
    }
}
