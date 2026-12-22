<?php
/**
 * Integration test — list row scoping must not depend on the module context.
 * ==========================================================================
 *
 * DataListAccessTest runs under a user module path, where the module managers
 * register their own-rows tables ($userTables). A request can also arrive under
 * an admin module path, or — through the REST API — with no module path at all.
 * In both of those $userTables is NOT filled, so own-rows scoping has to come from
 * BaseService::getListScopeClause(), which depends only on who is asking.
 *
 * This re-runs DataListAccessTest in a child process for each of the other two
 * contexts (the module path is a constant, so it needs a fresh process). An
 * Employee must never receive another employee's row in any of them.
 *
 * Run:  php test/integration/security/ListScopeContextsTest.php
 * Exit 0 = clean in every context; 1 = a leak in at least one.
 */

$contexts = array(
    'admin/employees' => 'an admin module path',
    'none' => 'no module path (the REST API)',
);

$failed = array();
foreach ($contexts as $modulePath => $label) {
    echo "\n" . str_repeat('#', 96) . "\n";
    echo "# List scoping under " . $label . "\n";
    echo str_repeat('#', 96) . "\n";

    putenv('ICEHRM_TEST_MODULE_PATH=' . $modulePath);
    $command = escapeshellarg(PHP_BINARY) . ' -d xdebug.mode=off '
        . escapeshellarg(__DIR__ . '/DataListAccessTest.php');
    passthru($command, $exitCode);
    if ($exitCode !== 0) {
        $failed[] = $label;
    }
}
putenv('ICEHRM_TEST_MODULE_PATH');

echo "\n" . str_repeat('=', 96) . "\n";
if ($failed) {
    echo "LIST SCOPE CONTEXTS  FAILED under: " . implode('; ', $failed) . "\n";
} else {
    echo "LIST SCOPE CONTEXTS  clean under every module context\n";
}
echo str_repeat('=', 96) . "\n";

exit($failed ? 1 : 0);
