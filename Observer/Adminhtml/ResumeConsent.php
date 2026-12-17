<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Observer\Adminhtml;

use Beehexa\McpServer\Controller\Adminhtml\Oauth\Consent;
use Magento\Backend\Model\Auth;
use Magento\Backend\Model\Session as BackendSession;
use Magento\Backend\Model\UrlInterface as BackendUrl;
use Magento\Framework\App\ActionFlag;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;

/**
 * Brings the person back to the consent page after Magento's login (and 2FA) detours.
 *
 * Magento sends a freshly logged-in admin to the startup page, not to the URL they asked for (when
 * secret keys are on), and 2FA does the same. So: when the consent URL is hit while logged out, the
 * request id is remembered in the backend session; the first startup-page request after login (with
 * 2FA satisfied, if installed) is redirected to the consent page instead.
 */
class ResumeConsent implements ObserverInterface
{
    private const CONSENT_PATH = '/beehexa_mcp/oauth/consent/';

    public function __construct(
        private readonly Auth $auth,
        private readonly BackendSession $session,
        private readonly BackendUrl $backendUrl,
        private readonly ActionFlag $actionFlag,
        private readonly ModuleManager $moduleManager,
        private readonly ObjectManagerInterface $objectManager
    ) {
    }

    public function execute(Observer $observer): void
    {
        /** @var HttpRequest $request */
        $request = $observer->getEvent()->getData('request');
        if (!$request instanceof HttpRequest) {
            return;
        }

        if (!$this->auth->isLoggedIn()) {
            if (preg_match('~' . preg_quote(self::CONSENT_PATH, '~') . 'request/([0-9a-f]{48})~', (string)$request->getOriginalPathInfo(), $m)) {
                $this->session->setData(Consent::SESSION_KEY, $m[1]);
            }

            return;
        }

        $pending = $this->session->getData(Consent::SESSION_KEY);
        if (!is_string($pending) || $pending === '' || $request->getFullActionName() !== 'adminhtml_dashboard_index') {
            return;
        }
        if ($this->moduleManager->isEnabled('Magento_TwoFactorAuth')) {
            $tfaSession = $this->objectManager->get(\Magento\TwoFactorAuth\Api\TfaSessionInterface::class);
            if (!$tfaSession->isGranted()) {
                return; // 2FA's own observer sends the person to the 2FA page; we resume afterwards
            }
        }

        $this->session->unsetData(Consent::SESSION_KEY);
        $this->actionFlag->set('', ActionInterface::FLAG_NO_DISPATCH, true);
        $observer->getEvent()->getData('controller_action')->getResponse()->setRedirect(
            $this->backendUrl->getUrl('beehexa_mcp/oauth/consent', ['request' => $pending, '_nosecret' => true])
        );
    }
}
