<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Controller\Oauth;

use Beehexa\McpServer\Model\Config;
use Beehexa\McpServer\Model\OAuth\Issuer;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Escaper;
use Psr\Log\LoggerInterface;

/**
 * Shared dependencies of the OAuth endpoints (keeps their constructors short).
 */
class Context
{
    public function __construct(
        public readonly HttpRequest $request,
        public readonly JsonFactory $jsonFactory,
        public readonly RawFactory $rawFactory,
        public readonly Config $config,
        public readonly Issuer $issuer,
        public readonly LoggerInterface $logger,
        public readonly Escaper $escaper
    ) {
    }
}
