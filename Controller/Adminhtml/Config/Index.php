<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Controller\Adminhtml\Config;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;

/**
 * HexaSync > MCP Server: endpoint URL, status and token management.
 */
class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Beehexa_McpServer::config';

    public function __construct(Context $context, private readonly PageFactory $pageFactory)
    {
        parent::__construct($context);
    }

    public function execute(): Page
    {
        return self::preparePage($this->pageFactory->create());
    }

    public static function preparePage(Page $page): Page
    {
        $page->setActiveMenu('Beehexa_McpServer::mcp_server');
        $page->getConfig()->getTitle()->prepend(__('MCP Server'));

        return $page;
    }
}
