<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\OAuth;

use Beehexa\McpServer\Model\Config;
use Magento\Framework\Acl\Builder as AclBuilder;
use Magento\User\Model\User;
use Magento\User\Model\UserFactory;

/**
 * What an admin user may grant: the store's maximum scopes, cut down to those their role's ACL
 * allows. Evaluated from the ACL tables (not the admin session), so it works at consent time and
 * again on every token use: a role change or a deactivated account takes effect immediately.
 */
class AdminScopes
{
    public function __construct(
        private readonly Config $config,
        private readonly AclBuilder $aclBuilder,
        private readonly UserFactory $userFactory
    ) {
    }

    /**
     * @return list<string> data scopes (no offline_access) this user may hold right now; [] if inactive
     */
    public function allowedFor(int $adminUserId): array
    {
        $user = $this->load($adminUserId);
        if ($user === null) {
            return [];
        }
        $acl = $this->aclBuilder->getAcl();
        $roleId = (string)$user->getAclRole();
        $out = [];
        foreach ($this->config->getOAuthMaxScopes() as $scope) {
            if (!Scope::isKnown($scope) || $scope === Scope::OFFLINE_ACCESS) {
                continue;
            }
            $resource = Scope::aclResource($scope);
            try {
                $allowed = $resource === null || $acl->isAllowed($roleId, $resource);
            } catch (\Exception) {
                $allowed = false;
            }
            if ($allowed && $scope === Scope::CUSTOMERS_PII && !$this->config->isPiiExposed()) {
                continue; // the store switch still has the last word on personal data
            }
            if ($allowed) {
                $out[] = $scope;
            }
        }

        return $out;
    }

    public function mayConnect(int $adminUserId): bool
    {
        $user = $this->load($adminUserId);
        if ($user === null) {
            return false;
        }
        try {
            return $this->aclBuilder->getAcl()->isAllowed((string)$user->getAclRole(), 'Beehexa_McpServer::connect');
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * Scopes a grant is worth right now: granted ∩ allowed for its user (plus offline_access as granted).
     *
     * @return list<string>
     */
    public function effective(Grant $grant): array
    {
        $allowed = $this->allowedFor($grant->adminUserId);
        $out = [];
        foreach ($grant->scopes as $scope) {
            if ($scope === Scope::OFFLINE_ACCESS || in_array($scope, $allowed, true)) {
                $out[] = $scope;
            }
        }

        return $out;
    }

    private function load(int $id): ?User
    {
        $user = $this->userFactory->create()->load($id);
        if (!$user->getId() || !(bool)$user->getIsActive() || !$user->getRole() || !$user->getRole()->getId()) {
            return null;
        }

        return $user;
    }
}
