<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Observer;

use Beehexa\McpServer\Model\OAuth\GrantRepository;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\User\Model\User;
use Psr\Log\LoggerInterface;

/**
 * Ends every connection of an admin account when its password changes, it is deactivated, or it is
 * deleted (admin_user_save_after / admin_user_delete_after). A new password is the usual response to
 * a leaked one: whatever was connected with the old credentials must not survive it.
 *
 * Role changes need no observer: scopes are re-evaluated on every request.
 */
class RevokeGrantsOnAccountChange implements ObserverInterface
{
    public function __construct(
        private readonly GrantRepository $grants,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(Observer $observer): void
    {
        $user = $observer->getEvent()->getData('object');
        if (!$user instanceof User || !$user->getId()) {
            return;
        }
        $reason = self::reason($user, $observer->getEvent()->getName());
        if ($reason === null) {
            return;
        }
        try {
            $revoked = $this->grants->revokeAllForUser((int)$user->getId());
        } catch (\Throwable $e) {
            // Must not break the admin's save; the next MCP request re-checks the account anyway.
            $this->logger->error('Beehexa_McpServer: could not revoke connections after account change', ['exception' => $e]);

            return;
        }
        if ($revoked > 0) {
            $this->logger->info(sprintf(
                'Beehexa_McpServer: ended %d AI connection(s) of admin "%s" (%s)',
                $revoked,
                (string)$user->getUserName(),
                $reason
            ));
        }
    }

    /**
     * @return string|null why the connections end, null when nothing relevant changed
     */
    public static function reason(User $user, ?string $event): ?string
    {
        if ($event !== null && str_ends_with($event, '_delete_after')) {
            return 'account deleted';
        }
        $wasActive = $user->getOrigData('is_active');
        if ($wasActive !== null && (int)$wasActive === 1 && (int)$user->getIsActive() === 0) {
            return 'account deactivated';
        }
        $oldHash = $user->getOrigData('password');
        $newHash = $user->getData('password');
        if ($oldHash !== null && $oldHash !== '' && $newHash !== null && $newHash !== '' && $newHash !== $oldHash) {
            return 'password changed';
        }

        return null;
    }
}
