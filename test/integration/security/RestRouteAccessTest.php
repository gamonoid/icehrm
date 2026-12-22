<?php
/**
 * Integration test — every REST route has an access policy, and it is the reviewed one.
 * ===================================================================================
 *
 * RestApiAuthGate refuses a request unless the route's access policy allows the
 * caller (see Classes\RouteAccess). A module's routes are limited to the users the
 * module is enabled for; a route every logged-in user may call has to be registered
 * inside RouteAccess::anyUser().
 *
 * This test registers the application's routes exactly as the API entry points do
 * and checks three things:
 *
 *   1. No route is left without a policy.
 *   2. The full table — every route, its policy, and whether an Admin, a Manager
 *      and an Employee may call it — matches the reviewed snapshot in
 *      snapshots/rest-route-access.txt. A new route, or a route whose access
 *      changed, shows up here as a difference and has to be reviewed.
 *   3. The gate picks the right policy for a request path.
 *
 * The snapshot is the place to read who can call what. When a difference is
 * intended, regenerate it and commit the result:
 *
 *   ICEHRM_UPDATE_SNAPSHOTS=1 php test/integration/security/RestRouteAccessTest.php
 *
 * Run:  php test/integration/security/RestRouteAccessTest.php
 * Exit 0 = all correct; 1 = a route without a policy, or a difference from the snapshot.
 */

require __DIR__ . '/../bootstrap.php';

use Classes\BaseService;
use Classes\IceRoute;
use Classes\RestApiAuthGate;
use Classes\RouteAccess;

if (!defined('REST_API_PATH')) {
    define('REST_API_PATH', '/');
}
$_SERVER['PHP_SELF'] = '/index.php';

RouteAccess::registerApplicationRoutes(BaseService::getInstance()->getModuleManagers());

function routeAccessUser($level)
{
    $u = new \Users\Common\Model\User();
    $u->id = 990000;
    $u->user_level = $level;
    $u->user_roles = null;
    return $u;
}

$roles = array(
    'A' => routeAccessUser('Admin'),
    'M' => routeAccessUser('Manager'),
    'E' => routeAccessUser('Employee'),
);

$pass = 0;
$fail = 0;
$failures = array();
function routeVerdict($desc, $ok, $detail = '')
{
    global $pass, $fail, $failures;
    if ($ok) {
        printf("  PASS  %s\n", $desc);
        $pass++;
    } else {
        printf("  FAIL  %s%s\n", $desc, $detail === '' ? '' : "\n        " . str_replace("\n", "\n        ", $detail));
        $fail++;
        $failures[] = $desc;
    }
}

// --- Build the table ------------------------------------------------------------
$lines = array();
$withoutPolicy = array();
foreach (IceRoute::$routes as $index => $route) {
    $method = IceRoute::$methods[$index];
    $path = '/' . ltrim(str_replace('//', '/', $route), '/');
    $policy = isset(IceRoute::$access[$index]) ? IceRoute::$access[$index] : null;
    $description = RouteAccess::describe($policy);

    if (RestApiAuthGate::isPublic($path, $method)) {
        $who = 'public';
    } else {
        $who = '';
        foreach ($roles as $flag => $user) {
            $who .= RouteAccess::allows($policy, $user) ? $flag : '-';
        }
        if ($description === RouteAccess::TYPE_NONE) {
            $withoutPolicy[] = $method . ' ' . $path;
        }
    }

    $lines[] = sprintf('%-7s %-62s %-36s %s', $method, $path, $description, $who);
}
$lines = array_values(array_unique($lines));
sort($lines);

$header = array(
    '# Who may call each REST route. Checked by RestRouteAccessTest.php; regenerate with',
    '#   ICEHRM_UPDATE_SNAPSHOTS=1 php test/integration/security/RestRouteAccessTest.php',
    '#',
    '# Columns: method, path, access policy, who may call it.',
    '#   A / M / E = Admin / Manager / Employee, with the default module settings.',
    '#   any-user  = every logged-in user; the handler checks ownership itself.',
    '#   module:…  = only users that module is enabled for.',
    '#   public    = no login needed (RestApiAuthGate allowlist).',
    '',
);
$actual = implode("\n", array_merge($header, $lines)) . "\n";

fwrite(STDOUT, "REST route access policies — " . count($lines) . " routes\n\n");

// --- 1. Every route has a policy --------------------------------------------------
routeVerdict(
    'every route has an access policy',
    empty($withoutPolicy),
    "registered outside RouteAccess::forModule()/anyUser():\n" . implode("\n", $withoutPolicy)
);

// --- 2. The table matches the reviewed snapshot -----------------------------------
$snapshotFile = __DIR__ . '/snapshots/rest-route-access.txt';
if (getenv('ICEHRM_UPDATE_SNAPSHOTS') === '1') {
    file_put_contents($snapshotFile, $actual);
    fwrite(STDOUT, "  snapshot written: " . $snapshotFile . "\n");
}
$expected = file_exists($snapshotFile) ? file_get_contents($snapshotFile) : '';
$expectedLines = array_filter(explode("\n", $expected), function ($l) {
    return $l !== '' && $l[0] !== '#';
});
$added = array_diff($lines, $expectedLines);
$removed = array_diff($expectedLines, $lines);
$diff = '';
foreach ($removed as $l) {
    $diff .= '- ' . $l . "\n";
}
foreach ($added as $l) {
    $diff .= '+ ' . $l . "\n";
}
routeVerdict(
    'route access matches the reviewed snapshot',
    $diff === '',
    "differences (- snapshot, + now). Review them; if intended, regenerate the snapshot:\n" . rtrim($diff)
);

// --- 3. The gate picks the right policy for a request ------------------------------
$decide = function ($method, $path, $user) {
    $policies = RestApiAuthGate::matchingPolicies($path, $method);
    if (empty($policies)) {
        return null;
    }
    foreach ($policies as $policy) {
        if (!RouteAccess::allows($policy, $user)) {
            return false;
        }
    }
    return true;
};

routeVerdict('Employee may read their own profile', $decide('GET', '/employees/me', $roles['E']) === true);
routeVerdict('Employee may list a per-employee record (pattern route)', $decide('GET', '/employees/12/leaves', $roles['E']) === true);
routeVerdict('Employee may NOT create an employee', $decide('POST', '/employees', $roles['E']) === false);
routeVerdict('Admin may create an employee', $decide('POST', '/employees', $roles['A']) === true);
routeVerdict('the method is part of the match (GET vs DELETE on one path)', $decide('DELETE', '/employees/12', $roles['E']) === false
    && $decide('GET', '/employees/12', $roles['E']) === true);
routeVerdict('a path that matches no route has no policy (the dispatcher answers 404)', $decide('GET', '/no-such-route', $roles['A']) === null);
routeVerdict('a user with no id is refused even an any-user route', RouteAccess::allows(array('type' => RouteAccess::TYPE_ANY_USER), new \Users\Common\Model\User()) === false);
routeVerdict('a route with no policy is refused for an Admin', RouteAccess::allows(array('type' => RouteAccess::TYPE_NONE), $roles['A']) === false);
routeVerdict('a route of an unknown module is refused for an Admin', RouteAccess::allows(array('type' => RouteAccess::TYPE_MODULE, 'group' => 'admin', 'name' => 'zz_no_such_module'), $roles['A']) === false);

// Restricted levels: every user has the self-service (Employee view) modules;
// a restricted user's roles decide which other modules they get.
$restrictedNoRole = routeAccessUser('Restricted Employee');
$restrictedAdminNoRole = routeAccessUser('Restricted Admin');
routeVerdict('a Restricted Employee may call a self-service module\'s route', $decide('GET', '/kudos/me', $restrictedNoRole) === true);
routeVerdict('a Restricted Employee may call an any-user route', $decide('GET', '/employees/me', $restrictedNoRole) === true);
routeVerdict('a Restricted Employee may NOT call an admin module\'s route', $decide('GET', '/demo-mode/status', $restrictedNoRole) === false);
routeVerdict('a Restricted Admin with no matching role may NOT call an admin module\'s route', $decide('GET', '/demo-mode/status', $restrictedAdminNoRole) === false
    && $decide('POST', '/employees', $restrictedAdminNoRole) === false);
routeVerdict('a Restricted Admin may still call a self-service module\'s route', $decide('GET', '/kudos/me', $restrictedAdminNoRole) === true);

echo "\n" . str_repeat('=', 64) . "\n";
printf("REST ROUTE ACCESS  PASS=%d  FAIL=%d\n", $pass, $fail);
if ($failures) {
    echo "FAILURES:\n  " . implode("\n  ", $failures) . "\n";
}
echo str_repeat('=', 64) . "\n";

exit($fail > 0 ? 1 : 0);
