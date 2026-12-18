<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Notification;

use Beehexa\McpServer\Model\Config;
use Beehexa\McpServer\Model\Notification\Notifier;
use Beehexa\McpServer\Model\OAuth\Grant;
use Magento\AdminNotification\Model\Inbox;
use Magento\AdminNotification\Model\InboxFactory;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\TransportInterface;
use Magento\Framework\Notification\MessageInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class NotifierTest extends TestCase
{
    private Config&MockObject $config;
    private Inbox&MockObject $inbox;
    private TransportBuilder&MockObject $builder;
    private TransportInterface&MockObject $transport;
    private LoggerInterface&MockObject $logger;
    /** @var array<string, string> */
    private array $cache = [];
    /** @var list<string> */
    private array $recipients = [];

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('isAdminInboxEnabled')->willReturn(true);
        $this->config->method('isEmailOnConnectEnabled')->willReturn(true);
        $this->config->method('getSecurityEmails')->willReturn([]);
        $this->inbox = $this->createMock(Inbox::class);
        $this->transport = $this->createMock(TransportInterface::class);
        $this->builder = $this->createMock(TransportBuilder::class);
        foreach (['setTemplateIdentifier', 'setTemplateOptions', 'setTemplateVars', 'setFromByScope'] as $method) {
            $this->builder->method($method)->willReturnSelf();
        }
        $this->builder->method('addTo')->willReturnCallback(function (string $to) {
            $this->recipients[] = $to;

            return $this->builder;
        });
        $this->builder->method('getTransport')->willReturn($this->transport);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    public function testConnectionCreatedAddsNoticeAndMailsOwner(): void
    {
        $this->inbox->expects($this->once())->method('add')
            ->with(MessageInterface::SEVERITY_NOTICE, $this->stringContains('jane connected Claude'), $this->stringContains('orders:read'), '');
        $this->transport->expects($this->once())->method('sendMessage');

        $this->notifier()->connectionCreated($this->grant(), 'jane@example.test', 'https://shop.example/admin/');

        $this->assertSame(['jane@example.test'], $this->recipients);
    }

    public function testSecurityAddressesGetConnectionMailToo(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('isAdminInboxEnabled')->willReturn(true);
        $config->method('isEmailOnConnectEnabled')->willReturn(false);
        $config->method('getSecurityEmails')->willReturn(['sec@example.test']);
        $this->transport->expects($this->once())->method('sendMessage');

        $this->notifier($config)->connectionCreated($this->grant(), 'jane@example.test', '');

        $this->assertSame(['sec@example.test'], $this->recipients);
    }

    public function testNoRecipientsNoMail(): void
    {
        $this->transport->expects($this->never())->method('sendMessage');
        $this->notifier()->connectionCreated($this->grant(), null, '');
    }

    public function testInboxOffSkipsInbox(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('isAdminInboxEnabled')->willReturn(false);
        $config->method('getSecurityEmails')->willReturn([]);
        $this->inbox->expects($this->never())->method('add');
        $this->notifier($config)->failedLoginFlood('203.0.113.9', 20);
    }

    public function testFloodAlertOncePerIpPerHour(): void
    {
        $this->inbox->expects($this->exactly(2))->method('add')->with(MessageInterface::SEVERITY_MAJOR, $this->anything(), $this->anything(), '');
        $notifier = $this->notifier();
        $notifier->failedLoginFlood('203.0.113.9', 20);
        $notifier->failedLoginFlood('203.0.113.9', 20);
        $notifier->failedLoginFlood('203.0.113.10', 20);
    }

    public function testMailFailureIsLoggedNotThrown(): void
    {
        $this->transport->method('sendMessage')->willThrowException(new \RuntimeException('smtp down'));
        $this->logger->expects($this->once())->method('warning');
        $this->notifier()->connectionCreated($this->grant(), 'jane@example.test', '');
    }

    public function testInboxFailureIsLoggedNotThrown(): void
    {
        $this->inbox->method('add')->willThrowException(new \RuntimeException('table missing'));
        $this->logger->expects($this->once())->method('warning');
        $this->notifier()->connectionCreated($this->grant(), null, '');
    }

    private function notifier(?Config $config = null): Notifier
    {
        $inboxFactory = $this->createMock(InboxFactory::class);
        $inboxFactory->method('create')->willReturn($this->inbox);
        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $store->method('getName')->willReturn('Shop');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getDefaultStoreView')->willReturn($store);
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturnCallback(fn (string $key) => $this->cache[$key] ?? false);
        $cache->method('save')->willReturnCallback(function (string $data, string $key) {
            $this->cache[$key] = $data;

            return true;
        });

        return new Notifier($config ?? $this->config, $inboxFactory, $this->builder, $storeManager, $cache, $this->logger);
    }

    private function grant(): Grant
    {
        return new Grant(5, 7, 'jane', 'client-1', 'Claude', 'claude', 'https://shop.example', ['orders:read', 'catalog:read'], null, '2026-12-18 08:00:00');
    }
}
