<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Controller\Adminhtml\Oauth;

use Beehexa\McpServer\Controller\Oauth\Authorize;
use Beehexa\McpServer\Model\Auth\TokenOptions;
use Beehexa\McpServer\Model\OAuth\AdminScopes;
use Beehexa\McpServer\Model\OAuth\AuthRequest;
use Beehexa\McpServer\Model\OAuth\AuthRequestRepository;
use Beehexa\McpServer\Model\OAuth\ClientRepository;
use Beehexa\McpServer\Model\OAuth\GrantRepository;
use Beehexa\McpServer\Model\OAuth\Scope;
use Beehexa\McpServer\Model\Config;
use Beehexa\McpServer\Model\Notification\Notifier;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth\Session as AdminSession;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Result\PageFactory;

/**
 * The consent page: GET shows what the app asks for, POST records Allow (→ code back to the app) or
 * Deny. Reached without the admin secret key (_publicActions) so the link from the authorize endpoint
 * works; Magento's login form appears first when the person is not logged in.
 */
class Consent extends Action implements HttpGetActionInterface, HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Beehexa_McpServer::connect';
    public const SESSION_KEY = 'beehexa_mcp_oauth_request';

    /** @var list<string> reachable without the admin secret key (the app links here) */
    protected $_publicActions = ['consent'];

    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory,
        private readonly RawFactory $rawFactory,
        private readonly AuthRequestRepository $requests,
        private readonly ClientRepository $clients,
        private readonly GrantRepository $grants,
        private readonly AdminScopes $adminScopes,
        private readonly AdminSession $adminSession,
        private readonly TokenOptions $tokenOptions,
        private readonly Config $config,
        private readonly Notifier $notifier
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $this->_session->unsetData(self::SESSION_KEY); // we are here; no need to come back
        $request = $this->requests->get((string)$this->getRequest()->getParam('request'));
        $now = time();
        if ($request === null || $request->isExpired($now) || $request->isConsented() || !$this->config->isOAuthEnabled()) {
            return $this->message(__('This connection request has expired. Start again from the app.'));
        }
        $client = $this->clients->find($request->clientId);
        if ($client === null) {
            return $this->message(__('This connection request has expired. Start again from the app.'));
        }
        $user = $this->adminSession->getUser();
        $allowed = $this->adminScopes->allowedFor((int)$user->getId());
        $offered = array_values(array_filter($request->scopes, static fn (string $s): bool => $s === Scope::OFFLINE_ACCESS || in_array($s, $allowed, true)));

        if ($this->getRequest()->isPost()) {
            return $this->decide($request, $client, $offered);
        }

        $page = $this->pageFactory->create();
        $page->getConfig()->getTitle()->prepend(__('Connect %1', $client->name));
        $page->setHeader('X-Frame-Options', 'DENY', true);
        $page->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0', true);
        $block = $page->getLayout()->getBlock('beehexa_mcp.oauth.consent');
        if ($block) {
            $cookie = $this->getRequest()->getCookie(\Beehexa\McpServer\Controller\Oauth\Authorize::BROWSER_COOKIE);
            $block->setData('auth_request', $request)->setData('client', $client)->setData('offered_scopes', $offered)
                ->setData('not_allowed_scopes', array_values(array_diff($request->scopes, $offered)))
                ->setData('started_here', $request->startedByBrowser(is_string($cookie) ? $cookie : null));
        }

        return $page;
    }

    /**
     * @param list<string> $offered
     */
    private function decide(AuthRequest $request, \Beehexa\McpServer\Model\OAuth\Client $client, array $offered): ResultInterface
    {
        if ($this->getRequest()->getParam('decision') !== 'allow') {
            $this->requests->delete($request->id);

            return $this->back(Authorize::withQuery($request->redirectUri, [
                'error' => 'access_denied', 'error_description' => 'The user denied the request.', 'iss' => $request->issuer,
            ] + ($request->state === null ? [] : ['state' => $request->state])));
        }

        $chosen = array_values(array_intersect($offered, array_map('strval', (array)$this->getRequest()->getParam('scopes', []))));
        if ($request->scopes !== [] && in_array(Scope::OFFLINE_ACCESS, $request->scopes, true) && $this->getRequest()->getParam('offline') !== '0') {
            $chosen[] = Scope::OFFLINE_ACCESS; // "stay connected" is on unless unticked
        }
        $chosen = array_values(array_unique($chosen));
        if (array_diff($chosen, [Scope::OFFLINE_ACCESS]) === []) {
            $this->messageManager->addErrorMessage(__('Choose at least one kind of data to share, or deny the request.'));

            return $this->resultRedirectFactory->create()->setPath('beehexa_mcp/oauth/consent', ['request' => $request->id, '_nosecret' => true]);
        }
        try {
            $websites = $this->tokenOptions->websites((array)$this->getRequest()->getParam('websites', []));
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());

            return $this->resultRedirectFactory->create()->setPath('beehexa_mcp/oauth/consent', ['request' => $request->id, '_nosecret' => true]);
        }

        $user = $this->adminSession->getUser();
        $grant = $this->grants->create((int)$user->getId(), (string)$user->getUserName(), $client, $request->issuer, $chosen, $websites);
        $code = $this->requests->consent($request, $grant->id);
        // Admin home, not a deep link: admin URLs carry a per-session secret key, so a stored one would be refused.
        $adminHome = rtrim((string)$this->_backendUrl->getBaseUrl(), '/') . '/' . $this->_backendUrl->getAreaFrontName() . '/';
        $this->notifier->connectionCreated($grant, (string)$user->getEmail() ?: null, $adminHome);

        return $this->back(Authorize::withQuery($request->redirectUri, [
            'code' => $code, 'iss' => $request->issuer,
        ] + ($request->state === null ? [] : ['state' => $request->state])));
    }

    private function back(string $url): Raw
    {
        return $this->rawFactory->create()->setHttpResponseCode(302)->setHeader('Location', $url, true)
            ->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0', true)->setContents('');
    }

    private function message(\Magento\Framework\Phrase $text): ResultInterface
    {
        $this->messageManager->addErrorMessage($text);

        return $this->resultRedirectFactory->create()->setPath('adminhtml/dashboard');
    }
}
