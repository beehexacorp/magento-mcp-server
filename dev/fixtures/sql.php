<?php
/**
 * Dev helper: run ONE SQL statement against the Magento DB and print the result as JSON
 * (rows for SELECT, affected row count otherwise). Table names are used as-is (no prefix).
 * For the dev stack's smoke tests only.
 *
 *   php dev-modules/magento-mcp-server/dev/fixtures/sql.php "SELECT ..." [bind1 bind2 ...]
 */
declare(strict_types=1);

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require getcwd() . '/app/bootstrap.php';

$sql = $argv[1] ?? '';
if ($sql === '') {
    fwrite(STDERR, "usage: sql.php \"<statement>\" [binds...]\n");
    exit(2);
}
$binds = array_slice($argv, 2);

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$conn = $om->get(ResourceConnection::class)->getConnection();

if (preg_match('/^\s*(SELECT|SHOW)\b/i', $sql)) {
    echo json_encode($conn->fetchAll($sql, $binds), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
} else {
    echo json_encode(['affected' => $conn->query($sql, $binds)->rowCount()]), "\n";
}
