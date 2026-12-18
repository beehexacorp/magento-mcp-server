<?php
/**
 * Dev fixture: activate / deactivate an admin user through the User model (so observers run).
 *
 * Usage (inside the php container, from the Magento root):
 *   php dev-modules/magento-mcp-server/dev/fixtures/admin-active.php <username> <1|0>
 */
declare(strict_types=1);

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\User\Model\UserFactory;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require getcwd() . '/app/bootstrap.php';

[$username, $active] = [(string)($argv[1] ?? ''), (string)($argv[2] ?? '')];
if ($username === '' || !in_array($active, ['0', '1'], true)) {
    fwrite(STDERR, "Usage: admin-active.php <username> <1|0>\n");
    exit(1);
}

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$user = $om->get(UserFactory::class)->create()->loadByUsername($username);
if (!$user->getId()) {
    fwrite(STDERR, "No admin user $username\n");
    exit(1);
}
$user->setIsActive((int)$active)->save();
echo "$username is_active=$active\n";
