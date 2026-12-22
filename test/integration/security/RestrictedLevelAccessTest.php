<?php
/**
 * Integration test — a restricted level is confined to the modules its roles cover.
 * =================================================================================
 *
 * Restricted Admin / Restricted Manager / Restricted Employee are their base level,
 * limited to the modules the user's roles are attached to (Modules.user_roles). The
 * menu and the module action dispatcher apply that; the generic data actions
 * (service.php a=get / getElement / add / delete, and data.php) judged only the
 * user LEVEL, so a restricted user held the base level's access to every model.
 * BaseService::checkSecureAccess() now applies the module rule too.
 *
 * Outside their modules a restricted user is an Employee: their own records and
 * own-rows lists, shared reference data, and the id/label pairs behind a form's
 * dropdowns.
 *
 * PART 1 — a Restricted Admin whose role covers one module (Job Details Setup):
 *          works inside it, is refused the Users, Settings and Employees data, and
 *          cannot change another login's level.
 * PART 2 — the same user against EVERY model: a list is refused unless the model
 *          belongs to the covered module, is shared reference data, or returns
 *          only the caller's own rows.
 * PART 3 — Restricted Manager and Restricted Employee are confined the same way.
 * PART 4 — the User model: even with a role on the Users module, only an Admin can
 *          change a login's level, roles, password or sign-in email, or create one.
 *
 * Run:  php test/integration/security/RestrictedLevelAccessTest.php
 * Exit 0 = all correct; 1 = at least one wrong verdict.
 */

require __DIR__ . '/../bootstrap.php';

use Classes\BaseService;
use Classes\ModuleAccessService;

$ctx = new TestContext();
$bs = BaseService::getInstance();
$modules = ModuleAccessService::getInstance();

$pass = 0;
$fail = 0;
$failures = array();
function restrictedVerdict($desc, $ok, $detail = '')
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

// --- Fixture ------------------------------------------------------------------------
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

/** A real login at $level holding the test role; returns [userId, employeeId]. */
$seedLogin = function ($level, $withRole = true) use ($ctx, $roleId) {
    $employee = $ctx->seedEmployee();
    $suffix = $employee . '_' . mt_rand(1000, 9999);
    $userId = $ctx->seedRow('Users', array(
        'employee' => $employee,
        'user_level' => $level,
        'username' => 'zztest_r' . $suffix,
        'email' => 'zztest_r' . $suffix . '@example.com',
        'user_roles' => $withRole ? json_encode(array($roleId)) : null,
        'password' => password_hash('zztest-' . mt_rand(), PASSWORD_BCRYPT),
    ));
    return array((int) $userId, (int) $employee);
};

$actAs = function ($userId, $employeeId) use ($bs) {
    \Utils\SessionUtils::saveSessionObject('admin_current_profile', null);
    $user = new \Users\Common\Model\User();
    $user->Load('id = ?', array($userId));
    $bs->setCurrentUser($user);
    $bs->setCurrentProfileId($employeeId);
    \Utils\SessionUtils::saveSessionObject('user', $user);
    return $user;
};

/** Run $action; true if it went through, false if access was refused. */
$allowed = function (callable $action) {
    try {
        $result = $action();
    } catch (\Throwable $e) {
        return false;
    }
    if ($result instanceof \Classes\IceResponse) {
        return $result->getStatus() === \Classes\IceResponse::SUCCESS;
    }
    return true;
};

$levelOf = function ($userId) use ($ctx) {
    $rows = $ctx->query("SELECT user_level FROM `Users` WHERE id = ?", array($userId));
    return $rows[0]['user_level'];
};

list($restrictedAdminId, $restrictedAdminEmp) = $seedLogin('Restricted Admin');
list($targetId, $targetEmp) = $seedLogin('Employee', false);
$jobTitleId = $ctx->seedRow('JobTitles', array('code' => 'ZZT' . mt_rand(100, 999), 'name' => 'ZZ Test Title'));
$otherContact = $ctx->seedRow('EmergencyContacts', array('employee' => $targetEmp, 'name' => 'ZZ Other'));
$ownContact = $ctx->seedRow('EmergencyContacts', array('employee' => $restrictedAdminEmp, 'name' => 'ZZ Own'));

$detachJobs = $attachRole('jobs', 'admin');

// --- PART 1: Restricted Admin, role on Job Details Setup only ---------------------------
fwrite(STDOUT, "PART 1 — Restricted Admin whose role covers Job Details Setup only\n\n");
$actAs($restrictedAdminId, $restrictedAdminEmp);

restrictedVerdict('lists job titles (inside their module)', $allowed(function () use ($bs) {
    return $bs->get('JobTitle');
}));
restrictedVerdict('opens a job title (inside their module)', $allowed(function () use ($bs, $jobTitleId) {
    return $bs->getElement('JobTitle', $jobTitleId);
}));
restrictedVerdict('lists pay grades (same module)', $allowed(function () use ($bs) {
    return $bs->get('PayGrade');
}));

restrictedVerdict('is REFUSED the list of logins', !$allowed(function () use ($bs) {
    return $bs->get('User');
}));
restrictedVerdict('is REFUSED another login\'s record', !$allowed(function () use ($bs, $targetId) {
    return $bs->getElement('User', $targetId);
}));
$allowed(function () use ($bs, $targetId) {
    return $bs->addElement('User', array('t' => 'User', 'id' => $targetId, 'user_level' => 'Admin'));
});
restrictedVerdict(
    'cannot promote another login to Admin',
    $levelOf($targetId) === 'Employee',
    'level is now ' . $levelOf($targetId)
);
restrictedVerdict('is REFUSED deleting another login', !$allowed(function () use ($bs, $targetId) {
    return $bs->deleteElement('User', $targetId);
}) && count($ctx->query("SELECT id FROM `Users` WHERE id = ?", array($targetId))) === 1);

foreach (array('Setting', 'EmployeeSalary', 'Module', 'UserRole') as $model) {
    restrictedVerdict("is REFUSED the list of $model", !$allowed(function () use ($bs, $model) {
        return $bs->get($model);
    }));
}

/** The owners of the rows a list returned, or null if the list was refused. */
$listOwners = function ($model, $ownerField) use ($bs) {
    try {
        $_REQUEST = array();
        $rows = $bs->get($model);
    } catch (\Throwable $e) {
        return null;
    }
    $owners = array();
    foreach ((array) $rows as $row) {
        if (is_object($row) && isset($row->{$ownerField})) {
            $owners[(string) $row->{$ownerField}] = true;
        }
    }
    // array_keys() turns numeric-string keys into integers.
    return array_map('strval', array_keys($owners));
};
// Like an Employee, they may list a self-service model — and get their own rows only.
foreach (array('EmergencyContact' => 'employee', 'Employee' => 'id') as $model => $ownerField) {
    $owners = $listOwners($model, $ownerField);
    restrictedVerdict(
        "a list of $model returns only their own rows",
        $owners === null || $owners === array() || $owners === array((string) $restrictedAdminEmp),
        'owners: ' . implode(',', (array) $owners)
    );
}
restrictedVerdict('is REFUSED a colleague\'s emergency contact', !$allowed(function () use ($bs, $otherContact) {
    return $bs->getElement('EmergencyContact', $otherContact);
}));

restrictedVerdict('still opens their OWN emergency contact', $allowed(function () use ($bs, $ownContact) {
    return $bs->getElement('EmergencyContact', $ownContact);
}));
restrictedVerdict('still reads shared reference data (countries)', $allowed(function () use ($bs) {
    return $bs->get('Country');
}));
restrictedVerdict('still gets the options for an employee dropdown', $allowed(function () use ($bs) {
    return $bs->getFieldValues('Employee', 'id', 'first_name+last_name', null);
}));

// --- PART 2: the same user against every model ------------------------------------------
fwrite(STDOUT, "\nPART 2 — every model, as that Restricted Admin\n\n");

// The models of the covered module: registered by the Job Details Setup module's
// manager, or naming admin/jobs themselves.
$covered = array();
foreach ($bs->getModuleManagers() as $manager) {
    $moduleObject = $manager->getModuleObject();
    if (is_array($moduleObject) && isset($moduleObject['name']) && $moduleObject['name'] === 'jobs'
        && $manager->getModuleType() === 'admin'
    ) {
        foreach ((array) $manager->getModelClasses() as $modelClass) {
            $covered[$modelClass] = true;
        }
    }
}

$sweep = array('refused' => 0, 'covered' => 0, 'reference' => 0, 'own' => 0);
$wrong = array();
foreach ($ctx->allModels() as $model => $fqcn) {
    try {
        $object = new $fqcn();
    } catch (\Throwable $e) {
        continue;
    }
    $table = $ctx->tableFor($object);
    if (!$table || !$ctx->tableExists($table)) {
        continue;
    }

    foreach ((array) $object->getModuleAccess() as $moduleAccess) {
        if ($moduleAccess->getName() === 'jobs' && $moduleAccess->getGroup() === 'admin') {
            $covered[$model] = true;
        }
    }

    $ownerField = $object->getUserOnlyMeAccessField();
    $hasOwnerColumn = !empty($ownerField) && $ctx->tableHasColumn($table, $ownerField);
    $isSharedReference = !$hasOwnerColumn && in_array('get', (array) $object->getUserAccess(), true);

    $rows = null;
    $listed = $allowed(function () use ($bs, $model, &$rows) {
        $_REQUEST = array();
        $rows = $bs->get($model);
        return $rows;
    });

    if (isset($covered[$model])) {
        $sweep['covered']++;
        if (!$listed) {
            $wrong[] = "$model — belongs to the covered module but the list was refused";
        }
    } elseif ($isSharedReference) {
        $sweep['reference']++;
    } elseif ($listed && $hasOwnerColumn && !$object->isSharedWithAllEmployees()) {
        // An own-rows list: allowed, as long as every row is the caller's own.
        $sweep['own']++;
        foreach ((array) $rows as $row) {
            if (is_object($row) && isset($row->{$ownerField})
                && (string) $row->{$ownerField} !== (string) $restrictedAdminEmp
            ) {
                $wrong[] = "$model — an own-rows list returned somebody else's row";
                break;
            }
        }
    } elseif ($listed && $hasOwnerColumn && $object->isSharedWithAllEmployees()) {
        $sweep['reference']++; // declared public to every employee (e.g. kudos)
    } else {
        $sweep['refused']++;
        if ($listed) {
            $wrong[] = "$model — outside the covered module, yet the list was allowed";
        }
    }
}
restrictedVerdict(
    sprintf(
        'lists follow the module rule on every model (%d refused, %d in the covered module, %d shared reference, %d own rows only)',
        $sweep['refused'],
        $sweep['covered'],
        $sweep['reference'],
        $sweep['own']
    ),
    empty($wrong) && $sweep['refused'] > 20 && $sweep['covered'] > 0 && $sweep['own'] > 0,
    "\n        " . implode("\n        ", $wrong)
);

// --- PART 3: Restricted Manager and Restricted Employee ----------------------------------
fwrite(STDOUT, "\nPART 3 — Restricted Manager and Restricted Employee\n\n");

foreach (array('Restricted Manager', 'Restricted Employee') as $level) {
    list($userId, $employeeId) = $seedLogin($level);
    $ownRow = $ctx->seedRow('EmergencyContacts', array('employee' => $employeeId, 'name' => 'ZZ Own'));
    $actAs($userId, $employeeId);

    restrictedVerdict("$level is REFUSED the list of logins", !$allowed(function () use ($bs) {
        return $bs->get('User');
    }));
    restrictedVerdict("$level is REFUSED a colleague's emergency contact", !$allowed(function () use ($bs, $otherContact) {
        return $bs->getElement('EmergencyContact', $otherContact);
    }));
    $owners = $listOwners('Employee', 'id');
    restrictedVerdict(
        "$level's list of employees returns only their own record",
        $owners === null || $owners === array() || $owners === array((string) $employeeId),
        'owners: ' . implode(',', (array) $owners)
    );
    $owners = $listOwners('EmergencyContact', 'employee');
    restrictedVerdict(
        "$level's list of emergency contacts returns only their own rows",
        $owners === array((string) $employeeId),
        'owners: ' . implode(',', (array) $owners)
    );
    restrictedVerdict("$level still opens their OWN emergency contact", $allowed(function () use ($bs, $ownRow) {
        return $bs->getElement('EmergencyContact', $ownRow);
    }));
    restrictedVerdict("$level still reads shared reference data", $allowed(function () use ($bs) {
        return $bs->get('Country');
    }));
}

// --- PART 4: the User model's own guard ----------------------------------------------------
fwrite(STDOUT, "\nPART 4 — only an Admin changes what access a login has\n\n");

$detachUsers = $attachRole('users', 'admin');
// A separate login: which modules a user's roles cover is worked out once per
// request, and the first login's answer for the User model is already known.
list($usersAdminId, $usersAdminEmp) = $seedLogin('Restricted Admin');
$actAs($usersAdminId, $usersAdminEmp);

restrictedVerdict('with a role on the Users module, a Restricted Admin lists logins', $allowed(function () use ($bs) {
    return $bs->get('User');
}));
$hashBefore = $ctx->query("SELECT password, email FROM `Users` WHERE id = ?", array($targetId));
$allowed(function () use ($bs, $targetId) {
    return $bs->addElement('User', array(
        't' => 'User', 'id' => $targetId, 'user_level' => 'Admin',
        'password' => 'zz-replaced', 'email' => 'zz-replaced@example.com',
    ));
});
$hashAfter = $ctx->query("SELECT password, email FROM `Users` WHERE id = ?", array($targetId));
restrictedVerdict('…but cannot promote a login to Admin', $levelOf($targetId) === 'Employee', 'level is now ' . $levelOf($targetId));
restrictedVerdict('…or replace its password or sign-in email', $hashBefore === $hashAfter);
$newUsername = 'zztest_new' . mt_rand(1000, 9999);
$allowed(function () use ($bs, $newUsername, $targetEmp) {
    return $bs->addElement('User', array(
        't' => 'User', 'username' => $newUsername, 'email' => $newUsername . '@example.com',
        'user_level' => 'Admin', 'employee' => $targetEmp,
    ));
});
restrictedVerdict(
    '…or create a login',
    count($ctx->query("SELECT id FROM `Users` WHERE username = ?", array($newUsername))) === 0
);
$ctx->query("DELETE FROM `Users` WHERE username = ?", array($newUsername));

// An Admin is unaffected.
list($adminId, $adminEmp) = $seedLogin('Admin', false);
$actAs($adminId, $adminEmp);
$target = $ctx->query("SELECT username, email FROM `Users` WHERE id = ?", array($targetId));
$allowed(function () use ($bs, $targetId, $target) {
    return $bs->addElement('User', array(
        't' => 'User', 'id' => $targetId, 'user_level' => 'Manager',
        'username' => $target[0]['username'], 'email' => $target[0]['email'],
    ));
});
restrictedVerdict('an Admin still changes a login\'s level', $levelOf($targetId) === 'Manager', 'level is ' . $levelOf($targetId));
restrictedVerdict('an Admin still lists logins and settings', $allowed(function () use ($bs) {
    $bs->get('User');
    return $bs->get('Setting');
}));

// --- Clean up -----------------------------------------------------------------------------
$detachUsers();
$detachJobs();
$ctx->query("DELETE FROM `EmergencyContacts` WHERE name IN ('ZZ Other', 'ZZ Own')");
$ctx->cleanup();

echo "\n" . str_repeat('=', 64) . "\n";
printf("RESTRICTED LEVEL ACCESS  PASS=%d  FAIL=%d\n", $pass, $fail);
if ($failures) {
    echo "FAILURES:\n  " . implode("\n  ", $failures) . "\n";
}
echo str_repeat('=', 64) . "\n";

exit($fail > 0 ? 1 : 0);
