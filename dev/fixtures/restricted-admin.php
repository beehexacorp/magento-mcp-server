<?php
/**
 * Dev fixture: an admin role granted ONLY the MCP Server ACL (plus its HexaSync parent),
 * and a user in it — to check the menu renders for a restricted role.
 *
 * Usage (inside the php container, from the Magento root):
 *   MCP_LIMITED_PW='...' php /var/www/modules/magento-mcp-server/dev/fixtures/restricted-admin.php
 * Idempotent: re-running resets the role's resources and the user's password.
 */
declare(strict_types=1);

use Magento\Authorization\Model\Acl\Role\Group as RoleGroup;
use Magento\Authorization\Model\RoleFactory;
use Magento\Authorization\Model\RulesFactory;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\User\Model\UserFactory;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require getcwd() . '/app/bootstrap.php';

const ROLE_NAME = 'MCP Server only (dev fixture)';
const USERNAME = 'mcp_limited';
const RESOURCES = ['Magento_Backend::admin', 'Beehexa_Base::hexasync', 'Beehexa_McpServer::config'];

$password = getenv('MCP_LIMITED_PW');
if (!is_string($password) || $password === '') {
    fwrite(STDERR, "Set MCP_LIMITED_PW\n");
    exit(1);
}

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');

$role = $om->get(RoleFactory::class)->create()->load(ROLE_NAME, 'role_name');
if (!$role->getId()) {
    $role->setRoleName(ROLE_NAME)
        ->setUserType((string)UserContextInterface::USER_TYPE_ADMIN)
        ->setParentId(0)
        ->setTreeLevel(1)
        ->setSortOrder(0)
        ->setRoleType(RoleGroup::ROLE_TYPE)
        ->save();
}
$om->get(RulesFactory::class)->create()->setRoleId($role->getId())->setResources(RESOURCES)->saveRel();

$user = $om->get(UserFactory::class)->create()->loadByUsername(USERNAME);
$user->setUsername(USERNAME)
    ->setFirstname('MCP')
    ->setLastname('Limited')
    ->setEmail('mcp_limited@example.test')
    ->setPassword($password)
    ->setIsActive(1)
    ->setRoleId($role->getId())
    ->save();

echo 'role ' . $role->getId() . ' resources=' . implode(',', RESOURCES) . '; user ' . USERNAME . " ready\n";
