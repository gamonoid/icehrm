<?php
/**
 * Integration test — REST access rules, checked over HTTP.
 * =======================================================
 *
 * RestRouteAccessTest checks each route's policy in-process. This test sends real
 * requests, so it also covers what an in-process test cannot: both API entry points
 * (api-rest.php and api-url-based.php), the router, and RestApiAuthGate actually
 * refusing a request before its handler runs.
 *
 * PART 1 — the gate. Anonymous requests get 401. A route in an Admin-only module
 *          gets 403 for an Employee and works for an Admin, through both entry
 *          points. A route every user may call works for an Employee.
 * PART 2 — every GET route, as an Employee, a Manager and an Admin. A route the
 *          policy refuses must answer 403; a route the policy allows must not be
 *          refused by the gate or answer 401. (Only GET routes are called, so the
 *          sweep changes nothing. Other methods are covered in-process.)
 * PART 3 — a per-employee list cannot be widened by request parameters: the
 *          caller's own rows come back, never a colleague's, whatever `filters`
 *          says. A Manager is held to the employee in the path the same way.
 *
 * Needs the app serving HTTP (test/integration/run.sh starts it). Set
 * ICEHRM_TEST_HTTP_BASE to point it elsewhere.
 *
 * Run:  php test/integration/security/RestHttpAccessTest.php
 * Exit 0 = all correct; 1 = at least one wrong answer, or the app is not reachable.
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

$pass = 0;
$fail = 0;
$failures = array();
function httpVerdict($desc, $ok, $detail = '')
{
    global $pass, $fail, $failures;
    if ($ok) {
        printf("  PASS  %s\n", $desc);
        $pass++;
    } else {
        printf("  FAIL  %s%s\n", $desc, $detail === '' ? '' : '  (' . $detail . ')');
        $fail++;
        $failures[] = $desc;
    }
}

fwrite(STDOUT, "REST access over HTTP — " . RestHttp::baseUrl() . "\n\n");

if (!RestHttp::isReachable()) {
    fwrite(STDOUT, "  FAIL  the app is not answering at " . RestHttp::baseUrl() . "/app/api/echo\n");
    fwrite(STDOUT, "        Start it (test/integration/run.sh does) or set ICEHRM_TEST_HTTP_BASE.\n");
    exit(1);
}

// --- Fixture: an Admin, a Manager with one report, and an unrelated Employee -------
$ctx = new TestContext();
list($mgrEmp, $subEmp, $otherEmp) = $ctx->ensureManagerFixture();
$adminEmp = $ctx->seedEmployee(array('first_name' => 'ZZAdmin'));

$actors = array(
    'Admin' => array('employee' => $adminEmp, 'level' => 'Admin'),
    'Manager' => array('employee' => $mgrEmp, 'level' => 'Manager'),
    'Employee' => array('employee' => $subEmp, 'level' => 'Employee'),
);
foreach ($actors as $name => $actor) {
    $user = $ctx->actAsRealUser($actor['employee'], $actor['level']);
    // An access token is encrypted with the user's password hash, so the throwaway
    // login needs one for its token to validate.
    $ctx->query(
        "UPDATE `Users` SET password = ? WHERE id = ?",
        array(password_hash('zztest-' . mt_rand(), PASSWORD_BCRYPT), $user->id)
    );
    $actors[$name]['userId'] = $user->id;
    $actors[$name]['token'] = RestHttp::tokenFor($user->id);
    $loaded = new \Users\Common\Model\User();
    $loaded->Load('id = ?', array($user->id));
    $actors[$name]['user'] = $loaded;
}

$get = function ($path, $actorName, $style = 'path') use ($actors) {
    $token = $actorName === null ? null : $actors[$actorName]['token'];
    return RestHttp::request('GET', $path, $token, $style);
};

// --- PART 1: the gate -------------------------------------------------------------
fwrite(STDOUT, "PART 1 — the gate\n\n");

foreach (array('path', 'url') as $style) {
    $label = $style === 'path' ? 'api-rest.php' : 'api-url-based.php';

    list($status) = $get('/employees/me', null, $style);
    httpVerdict("[$label] anonymous request is refused with 401", $status === 401, "got $status");

    list($status, $body) = $get('/demo-mode/status', 'Employee', $style);
    httpVerdict(
        "[$label] Employee is refused an Admin-only module's route",
        RestHttp::deniedByGate($status, $body),
        "got $status"
    );

    list($status) = $get('/demo-mode/status', 'Admin', $style);
    httpVerdict("[$label] Admin may call the same route", $status === 200, "got $status");

    list($status, $body) = $get('/employees/me', 'Employee', $style);
    $me = json_decode($body, true);
    httpVerdict(
        "[$label] Employee reads their own profile",
        $status === 200 && is_array($me) && isset($me['id']) && (int) $me['id'] === (int) $subEmp,
        "got $status"
    );
}

list($status) = $get('/no-such-route', 'Admin');
httpVerdict('a path that matches no route answers 404', $status === 404, "got $status");

// --- PART 2: every GET route, per role ---------------------------------------------
fwrite(STDOUT, "\nPART 2 — every GET route, per role\n\n");

RouteAccess::registerApplicationRoutes(BaseService::getInstance()->getModuleManagers());

$sweepProblems = array();
$serverErrors = array();
$counts = array('refused' => 0, 'allowed' => 0);
$seen = array();
foreach (IceRoute::$routes as $index => $route) {
    if (IceRoute::$methods[$index] !== 'GET') {
        continue;
    }
    $policy = isset(IceRoute::$access[$index]) ? IceRoute::$access[$index] : null;

    foreach ($actors as $name => $actor) {
        $path = RestHttp::concretePath($route, $actor['employee']);
        if (isset($seen[$name . ' ' . $path]) || RestApiAuthGate::isPublic($path, 'GET')) {
            continue;
        }
        $seen[$name . ' ' . $path] = true;

        // What the gate should decide for this request: every route the path
        // matches has to allow the caller, exactly as the gate itself works it out.
        $shouldAllow = true;
        foreach (RestApiAuthGate::matchingPolicies($path, 'GET') as $matched) {
            if (!RouteAccess::allows($matched, $actor['user'])) {
                $shouldAllow = false;
            }
        }

        list($status, $body) = $get($path, $name);
        $denied = RestHttp::deniedByGate($status, $body);

        if (!$shouldAllow) {
            $counts['refused']++;
            if (!$denied) {
                $sweepProblems[] = "$name GET $path — the policy refuses this, but the answer was $status";
            }
            continue;
        }

        $counts['allowed']++;
        if ($denied || $status === 401) {
            $sweepProblems[] = "$name GET $path — the policy allows this, but the answer was $status";
        } elseif ($status >= 500) {
            $serverErrors[] = "$name GET $path — $status";
        }
    }
}

httpVerdict(
    sprintf(
        'the gate answers every GET route as its policy says (%d refused, %d allowed)',
        $counts['refused'],
        $counts['allowed']
    ),
    empty($sweepProblems),
    "\n        " . implode("\n        ", $sweepProblems)
);
if ($serverErrors) {
    fwrite(STDOUT, "  NOTE  " . count($serverErrors) . " allowed request(s) answered 5xx with the sweep's placeholder ids:\n");
    foreach ($serverErrors as $line) {
        fwrite(STDOUT, "        " . $line . "\n");
    }
}

// --- PART 3: a per-employee list cannot be widened ----------------------------------
fwrite(STDOUT, "\nPART 3 — per-employee lists hold their scope\n\n");

$ownRow = (string) $ctx->seedRow('EmployeeEducations', array('employee' => $subEmp));
$otherRow = (string) $ctx->seedRow('EmployeeEducations', array('employee' => $otherEmp));

/** The ids of the rows a list response returned, or null if it was not a list. */
$listedIds = function ($body) {
    $start = strpos($body, '{');
    $json = json_decode($start === false ? $body : substr($body, $start), true);
    if (!is_array($json) || !isset($json['data']) || !is_array($json['data'])) {
        return null;
    }
    $ids = array();
    foreach ($json['data'] as $row) {
        if (is_array($row) && isset($row['id'])) {
            $ids[] = (string) $row['id'];
        }
    }
    return $ids;
};

$hostile = array(
    'no filters' => '',
    'filters that are not JSON' => '&filters=x',
    'filters naming a colleague' => '&filters=' . rawurlencode(json_encode(array('employee' => (string) $otherEmp))),
    'filters with an empty object' => '&filters=' . rawurlencode('{}'),
);

foreach ($hostile as $label => $extra) {
    foreach (array('path', 'url') as $style) {
        list($status, $body) = $get("/employees/$subEmp/educations?limit=1000" . $extra, 'Employee', $style);
        $ids = $listedIds($body);
        $ok = $status === 200 && is_array($ids)
            && in_array($ownRow, $ids, true) && !in_array($otherRow, $ids, true);
        httpVerdict(
            "Employee's own list, $label [$style]: own row only",
            $ok,
            "status $status, rows " . (is_array($ids) ? implode(',', $ids) : 'none')
        );
    }
}

list($status, $body) = $get("/employees/$otherEmp/educations?limit=1000", 'Employee');
httpVerdict("Employee is refused a colleague's list", $status === 403, "got $status");

list($status, $body) = $get(
    "/employees/$subEmp/educations?limit=1000&filters=" . rawurlencode(json_encode(array('employee' => (string) $otherEmp))),
    'Manager'
);
$ids = $listedIds($body);
httpVerdict(
    "Manager listing a report stays on that report, whatever filters says",
    $status === 200 && is_array($ids) && in_array($ownRow, $ids, true) && !in_array($otherRow, $ids, true),
    "status $status, rows " . (is_array($ids) ? implode(',', $ids) : 'none')
);

list($status) = $get("/employees/$otherEmp/educations?limit=1000", 'Manager');
httpVerdict("Manager is refused the list of an employee outside their team", $status === 403, "got $status");

list($status, $body) = $get("/employees/$otherEmp/educations?limit=1000", 'Admin');
$ids = $listedIds($body);
httpVerdict(
    "Admin may list any employee's records",
    $status === 200 && is_array($ids) && in_array($otherRow, $ids, true),
    "status $status"
);

$ctx->query("DELETE FROM `EmployeeEducations` WHERE id IN (?, ?)", array($ownRow, $otherRow));
foreach ($actors as $actor) {
    $ctx->query("DELETE FROM `RestAccessTokens` WHERE userId = ?", array($actor['userId']));
}
$ctx->cleanup();

echo "\n" . str_repeat('=', 64) . "\n";
printf("REST HTTP ACCESS  PASS=%d  FAIL=%d\n", $pass, $fail);
if ($failures) {
    echo "FAILURES:\n  " . implode("\n  ", $failures) . "\n";
}
echo str_repeat('=', 64) . "\n";

exit($fail > 0 ? 1 : 0);
