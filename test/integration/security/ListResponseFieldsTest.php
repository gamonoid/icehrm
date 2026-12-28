<?php
/**
 * What a list hands back, per viewer — the fields, not the rows.
 *
 *   PART 1  The employee list through BaseService::getData() (the data.php path)
 *           applies Employee::getFieldsVisibleTo(), as get() and getElement() do:
 *           a colleague gets the directory fields; the employee themselves, an
 *           Admin, a Manager over that employee, a role with all employee data and
 *           a restricted level inside its modules get the full record.
 *   PART 2  No list or record of logins carries the stored login secrets.
 *   PART 3  The approval chain is not set by editing the employee record, except
 *           by an Admin or a role with all employee data.
 *   PART 4  Updating a time entry applies the rules adding one does.
 *   PART 5  The menu offers a restricted level only the modules it may open.
 *
 * Exit 0 = all correct; 1 = at least one wrong verdict.
 */

require __DIR__ . '/../bootstrap.php';

use Classes\BaseService;
use Classes\IceResponse;
use Classes\MenuService;
use Classes\ModuleAccessService;

$ctx = new TestContext();
$bs = BaseService::getInstance();
$modules = ModuleAccessService::getInstance();

$pass = 0;
$fail = 0;
function fieldsVerdict($desc, $ok, $detail = '')
{
    global $pass, $fail;
    if ($ok) {
        printf("  PASS  %s\n", $desc);
        $pass++;
    } else {
        printf("  FAIL  %s%s\n", $desc, $detail === '' ? '' : '  (' . $detail . ')');
        $fail++;
    }
}

// --- Fixture ------------------------------------------------------------------------
list($mgr, $sub, $other) = $ctx->ensureManagerFixture();
foreach (array($mgr, $sub, $other) as $emp) {
    $ctx->query(
        "UPDATE `Employees` SET ssn_num = ?, private_email = ?, timezone = 'Europe/Berlin' WHERE id = ?",
        array('ZZSSN-' . $emp, 'zzprivate' . $emp . '@example.com', $emp)
    );
}

$roleId = (string) $ctx->seedRow('UserRoles', array('name' => 'zztest_role_' . mt_rand(1000, 9999)));

/** Attach $roleId to a module (database row and the loaded copy); returns a restore callback. */
$attachRole = function ($name, $group) use ($ctx, $modules, $roleId) {
    $module = $modules->getModule($name, $group);
    $before = $module->user_roles;
    $roles = json_decode((string) $before, true);
    $roles = is_array($roles) ? $roles : array();
    $roles[] = $roleId;
    $module->user_roles = json_encode($roles);
    $ctx->query("UPDATE `Modules` SET user_roles = ? WHERE id = ?", array($module->user_roles, $module->id));

    return function () use ($ctx, $module, $before) {
        $module->user_roles = $before;
        $ctx->query("UPDATE `Modules` SET user_roles = ? WHERE id = ?", array($before, $module->id));
    };
};

/** Act as a real login for $empId at $level, optionally holding the test role. */
$login = function ($empId, $level, $withRole = false) use ($ctx, $bs, $roleId) {
    $suffix = $empId . '_' . mt_rand(1000, 9999);
    $userId = $ctx->seedRow('Users', array(
        'employee' => $empId,
        'user_level' => $level,
        'username' => 'zztest_f' . $suffix,
        'email' => 'zztest_f' . $suffix . '@example.com',
        'user_roles' => $withRole ? json_encode(array($roleId)) : null,
        'password' => password_hash('zztest-' . mt_rand(), PASSWORD_BCRYPT),
    ));
    \Utils\SessionUtils::saveSessionObject('admin_current_profile', null);
    $user = new \Users\Common\Model\User();
    $user->Load('id = ?', array($userId));
    $bs->setCurrentUser($user);
    $bs->setCurrentProfileId($empId);
    \Utils\SessionUtils::saveSessionObject('user', $user);

    return $user;
};

/** The employee list as data.php asks for it; [id => row], or null if refused. */
$listEmployees = function ($isSub = false) use ($bs) {
    $_REQUEST = $isSub ? array('type' => 'sub') : array();
    try {
        $rows = $bs->getData('Employee', null, null, null, ' LIMIT 0, 100000', null, '', $isSub, false, array());
    } catch (\Throwable $e) {
        return null;
    }
    $byId = array();
    foreach ((array) $rows as $row) {
        if (is_object($row) && isset($row->id)) {
            $byId[(string) $row->id] = $row;
        }
    }

    return $byId;
};

/** PHP turns numeric array keys into integers; compare ids as strings. */
$idsOf = function ($rows) {
    return $rows === null ? null : array_map('strval', array_keys($rows));
};

$hasPrivate = function ($row) {
    return isset($row->ssn_num) || isset($row->private_email);
};
$hasFull = function ($row, $emp) {
    return isset($row->ssn_num) && $row->ssn_num === 'ZZSSN-' . $emp;
};

// --- PART 1: fields on the employee list ----------------------------------------------
fwrite(STDOUT, "PART 1 — fields on the employee list (getData, the data.php path)\n\n");

$login($sub, 'Employee');
$rows = $listEmployees();
fieldsVerdict('an Employee lists their own record only', $idsOf($rows) === array((string) $sub));
fieldsVerdict('…with all of its fields', isset($rows[(string) $sub]) && $hasFull($rows[(string) $sub], $sub));

// $mgr supervises $sub, but signs in at the Employee level.
$login($mgr, 'Employee');
$rows = $listEmployees(true);
$report = isset($rows[(string) $sub]) ? $rows[(string) $sub] : null;
fieldsVerdict('an Employee-level supervisor lists a direct report', $report !== null);
fieldsVerdict('…with the directory fields', $report !== null && isset($report->first_name) && $report->first_name === 'ZZSub');
fieldsVerdict('…and none of the private ones', $report !== null && !$hasPrivate($report));
fieldsVerdict('…and no unrelated employee', $rows !== null && !isset($rows[(string) $other]));

$login($mgr, 'Manager');
$rows = $listEmployees();
fieldsVerdict(
    'a Manager lists their report with the full record',
    isset($rows[(string) $sub]) && $hasFull($rows[(string) $sub], $sub)
);
fieldsVerdict('…and their own', isset($rows[(string) $mgr]) && $hasFull($rows[(string) $mgr], $mgr));
fieldsVerdict('…and no unrelated employee', $rows !== null && !isset($rows[(string) $other]));

$login($mgr, 'Admin');
$rows = $listEmployees();
fieldsVerdict(
    'an Admin lists every employee with the full record',
    isset($rows[(string) $other]) && $hasFull($rows[(string) $other], $other)
    && isset($rows[(string) $sub]) && $hasFull($rows[(string) $sub], $sub)
);

// A restricted level outside its modules is an Employee here.
$detachJobs = $attachRole('jobs', 'admin');
$login($mgr, 'Restricted Admin', true);
$rows = $listEmployees();
fieldsVerdict(
    'a Restricted Admin with a role on another module lists their own record only',
    $idsOf($rows) === array((string) $mgr)
);
$detachJobs();

// …and its base level inside them.
$detachEmployees = $attachRole('employees', 'admin');
$login($mgr, 'Restricted Admin', true);
$rows = $listEmployees();
fieldsVerdict(
    'a Restricted Admin with a role on Employees lists every employee with the full record',
    isset($rows[(string) $other]) && $hasFull($rows[(string) $other], $other)
);
$record = null;
try {
    $record = $bs->getElement('Employee', $other);
} catch (\Throwable $e) {
}
fieldsVerdict('…and opens one with the full record', $record !== null && $hasFull($record, $other));

$login($mgr, 'Restricted Manager', true);
$rows = $listEmployees();
fieldsVerdict(
    'a Restricted Manager with a role on Employees lists their report with the full record',
    isset($rows[(string) $sub]) && $hasFull($rows[(string) $sub], $sub) && !isset($rows[(string) $other])
);
$detachEmployees();

// --- PART 2: login secrets ------------------------------------------------------------
fwrite(STDOUT, "\nPART 2 — no list or record of logins carries the login secrets\n\n");

$secrets = array('password', 'login_hash', 'googleUserData', 'wrong_password_count', 'last_wrong_attempt_at');
$carriesSecret = function ($rows) use ($secrets) {
    foreach ((array) $rows as $row) {
        foreach ($secrets as $field) {
            if (isset($row->$field)) {
                return $field;
            }
        }
    }
    return null;
};

$admin = $login($mgr, 'Admin');
$list = $bs->get('User');
fieldsVerdict('an Admin lists logins (service.php a=get)', is_array($list) && count($list) > 0);
$usernames = 0;
foreach ((array) $list as $row) {
    $usernames += isset($row->username) ? 1 : 0;
}
fieldsVerdict('…with their usernames', $usernames === count((array) $list));
fieldsVerdict('…and no login secret', $carriesSecret($list) === null, 'found ' . $carriesSecret($list));

$_REQUEST = array();
$list = $bs->getData('User', null, null, null, ' LIMIT 0, 100000', null, '', false, false, array());
fieldsVerdict('the data.php list of logins carries none either', is_array($list) && count($list) > 0 && $carriesSecret($list) === null);
$one = $bs->getElement('User', $admin->id);
fieldsVerdict('nor does a single login', is_object($one) && $carriesSecret(array($one)) === null);

$detachUsers = $attachRole('users', 'admin');
$login($other, 'Restricted Admin', true);
$list = null;
try {
    $list = $bs->get('User');
} catch (\Throwable $e) {
}
fieldsVerdict(
    'a Restricted Admin with a role on Users lists logins, without the secrets',
    is_array($list) && count($list) > 0 && $carriesSecret($list) === null
);
$detachUsers();

// --- PART 3: the approval chain -------------------------------------------------------
fwrite(STDOUT, "\nPART 3 — the approval chain is not set by editing the employee record\n\n");

$approverOf = function ($emp) use ($ctx) {
    $rows = $ctx->query("SELECT approver1, middle_name FROM `Employees` WHERE id = ?", array($emp));
    return $rows[0];
};

$login($mgr, 'Manager');
try {
    $bs->addElement('Employee', array(
        't' => 'Employee', 'id' => $sub, 'approver1' => $other, 'middle_name' => 'ZZEdited',
    ));
} catch (\Throwable $e) {
}
$after = $approverOf($sub);
fieldsVerdict('a Manager editing a report does not set an approver', empty($after['approver1']), 'approver1 is ' . $after['approver1']);
fieldsVerdict('…while the rest of the edit is saved', $after['middle_name'] === 'ZZEdited');

$login($other, 'Admin');
try {
    $bs->addElement('Employee', array('t' => 'Employee', 'id' => $sub, 'approver1' => $other));
} catch (\Throwable $e) {
}
$after = $approverOf($sub);
fieldsVerdict('an Admin still sets one', (string) $after['approver1'] === (string) $other, 'approver1 is ' . $after['approver1']);
$ctx->query("UPDATE `Employees` SET approver1 = NULL WHERE id = ?", array($sub));

// --- PART 4: time entry update --------------------------------------------------------
fwrite(STDOUT, "\nPART 4 — updating a time entry applies the rules adding one does\n\n");

/** The endpoint, fed a request body directly (php://input is empty in CLI). */
class ZZTimesheetEndPoint extends \TimeSheets\Rest\TimesheetRestEndPoint
{
    public $body = array();

    public function getRequestBody()
    {
        return $this->body;
    }
}

$sheetId = $ctx->seedRow('EmployeeTimeSheets', array(
    'employee' => $sub, 'date_start' => '2031-03-03', 'date_end' => '2031-03-09', 'status' => 'Pending',
));
$entryId = $ctx->seedRow('EmployeeTimeEntry', array(
    'employee' => $sub, 'timesheet' => $sheetId, 'project' => null, 'details' => 'ZZ entry',
    'date_start' => '2031-03-04 09:00:00', 'date_end' => '2031-03-04 10:00:00',
    'time_start' => '09:00', 'time_end' => '10:00', 'status' => 'Active',
));
$entry = function () use ($ctx, $entryId) {
    $rows = $ctx->query("SELECT date_start, date_end, project, details FROM `EmployeeTimeEntry` WHERE id = ?", array($entryId));
    return $rows[0];
};
$original = $entry();

$owner = $login($sub, 'Employee');
$endPoint = new ZZTimesheetEndPoint();
$update = function (array $body) use ($endPoint, $owner, $entryId) {
    $endPoint->body = $body;
    try {
        return $endPoint->updateTimeEntry($owner, $entryId);
    } catch (\Throwable $e) {
        return new IceResponse(IceResponse::ERROR, $e->getMessage(), 500);
    }
};
$refused = function ($response) {
    return $response instanceof IceResponse && $response->getStatus() === IceResponse::ERROR;
};

$r = $update(array('date' => '2031-03-04', 'start_time' => '11:00', 'end_time' => '10:00'));
fieldsVerdict('an end time before the start time is refused', $refused($r) && $entry() === $original);
$r = $update(array('date' => '2031-04-20', 'start_time' => '09:00', 'end_time' => '10:00'));
fieldsVerdict('a date outside the timesheet period is refused', $refused($r) && $entry() === $original);
$r = $update(array('project' => 987654321));
fieldsVerdict('a project that does not exist is refused', $refused($r) && $entry() === $original);

$r = $update(array('details' => 'ZZ edited'));
$now = $entry();
fieldsVerdict(
    'editing only the details still saves',
    !$refused($r) && $now['details'] === 'ZZ edited' && $now['date_start'] === $original['date_start']
);
$r = $update(array('date' => '2031-03-05', 'start_time' => '13:00', 'end_time' => '15:30'));
$now = $entry();
fieldsVerdict(
    'a valid change of day and times still saves',
    !$refused($r) && substr($now['date_start'], 0, 16) === '2031-03-05 13:00' && substr($now['date_end'], 0, 16) === '2031-03-05 15:30',
    $refused($r) ? (string) json_encode($r->getData()) : $now['date_start']
);

$stranger = $login($other, 'Employee');
$endPoint->body = array('details' => 'ZZ not mine');
$r = $endPoint->updateTimeEntry($stranger, $entryId);
fieldsVerdict('another employee is refused the entry', $refused($r) && $entry()['details'] === 'ZZ edited');

$ctx->query("DELETE FROM `EmployeeTimeEntry` WHERE id = ?", array($entryId));
$ctx->query("DELETE FROM `EmployeeTimeSheets` WHERE id = ?", array($sheetId));

// --- PART 5: the menu -----------------------------------------------------------------
fwrite(STDOUT, "\nPART 5 — the menu offers a restricted level only the modules it may open\n\n");

$menus = MenuService::getInstance();
$item = function ($name, array $levels) use ($roleId) {
    return array('name' => $name, 'label' => $name, 'user_levels' => $levels, 'user_roles' => array($roleId));
};
$menus->setRawMenus(
    array(array('name' => 'ZZ Group', 'menu' => array(
        $item('zz_admin_only', array('Admin')),
        $item('zz_admin_manager', array('Admin', 'Manager')),
    ))),
    array(),
    array()
);
$adminItems = function ($level, $withRole) use ($menus, $roleId) {
    $user = new \Users\Common\Model\User();
    $user->id = 990000 + mt_rand(1, 9999);
    $user->user_level = $level;
    $user->user_roles = $withRole ? json_encode(array($roleId)) : null;
    $names = array();
    $view = $menus->getViewMenus($user);
    foreach ($view['admin'] as $group) {
        foreach ($group['items'] as $entry) {
            $names[] = $entry['name'];
        }
    }
    sort($names);
    return $names;
};

fieldsVerdict(
    'a Restricted Admin with the role sees both modules',
    $adminItems('Restricted Admin', true) === array('zz_admin_manager', 'zz_admin_only')
);
fieldsVerdict(
    'a Restricted Manager with the role sees the Manager module, not the Admin-only one',
    $adminItems('Restricted Manager', true) === array('zz_admin_manager')
);
fieldsVerdict('a Restricted Employee with the role sees neither', $adminItems('Restricted Employee', true) === array());
fieldsVerdict('a restricted level without the role sees neither', $adminItems('Restricted Admin', false) === array());
fieldsVerdict(
    'an Admin and a Manager see what their level allows',
    $adminItems('Admin', false) === array('zz_admin_manager', 'zz_admin_only')
    && $adminItems('Manager', false) === array('zz_admin_manager')
);
fieldsVerdict(
    'an Employee holding the role still sees a role-attached module',
    $adminItems('Employee', true) === array('zz_admin_manager', 'zz_admin_only')
);

// --- Clean up -------------------------------------------------------------------------
$ctx->cleanup();

echo "\n" . str_repeat('=', 64) . "\n";
printf("LIST RESPONSE FIELDS  PASS=%d  FAIL=%d\n", $pass, $fail);
echo str_repeat('=', 64) . "\n";
exit($fail === 0 ? 0 : 1);
