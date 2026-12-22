<?php
/**
 * Integration test — ModuleScopeResolver::isAuthorized() for extension modules.
 * ============================================================================
 *
 * A data request can name the module it belongs to (mg/mn). For extensions the
 * name is "<extension>|<admin|user>", and the type decides the data scope. The
 * resolver must check the exact module named (extension AND type), not only the
 * extension name, so an extension that is open to a user cannot be used to
 * select its admin scope.
 *
 * PART 1 uses every extension module registered in the database (as loaded by
 * ExtensionManager during boot): for each, the verdict must match that module's
 * own user_levels, and a type with no module must be denied.
 * PART 2 pins the decision with synthetic modules, independent of the seed data.
 *
 * Run:  php test/integration/security/ModuleScopeResolverTest.php
 * Exit 0 = all cases correct; 1 = at least one wrong verdict.
 */

require __DIR__ . '/../bootstrap.php';

use Classes\ModuleAccessService;
use Classes\ModuleScopeResolver;

function scopeUser($level)
{
    $u = new \Users\Common\Model\User();
    $u->user_level = $level;
    $u->user_roles = null;
    return $u;
}

$pass = 0;
$fail = 0;
$failures = array();

function expectScope($desc, $group, $name, $user, $expected)
{
    global $pass, $fail, $failures;
    $got = ModuleScopeResolver::isAuthorized($group, $name, $user);
    if ($got === $expected) {
        printf("  PASS  %s\n", $desc);
        $pass++;
    } else {
        printf("  FAIL  %s  (expected %s, got %s)\n", $desc, var_export($expected, true), var_export($got, true));
        $fail++;
        $failures[] = $desc;
    }
}

$levels = array('Admin', 'Manager', 'Employee');
$svc = ModuleAccessService::getInstance();

// --- PART 1: the installed extension modules ------------------------------------
fwrite(STDOUT, "PART 1 — installed extension modules\n\n");

$moduleModel = new \Modules\Common\Model\Module();
$rows = $moduleModel->Find("update_path like ?", array('extension>%'));
$byName = array();
foreach ($rows as $row) {
    $byName[$row->name][$row->mod_group] = $row;
}

foreach ($byName as $extName => $types) {
    foreach (array('admin', 'user') as $type) {
        foreach ($levels as $level) {
            $user = scopeUser($level);
            if (isset($types[$type])) {
                $expected = $svc->userMayAccessModuleLevels(
                    json_decode($types[$type]->user_levels, true),
                    json_decode($types[$type]->user_roles, true),
                    $user
                );
                $desc = sprintf('%s|%s as %s follows that module\'s user_levels', $extName, $type, $level);
            } else {
                $expected = false;
                $desc = sprintf('%s|%s as %s is denied (no %s module)', $extName, $type, $level, $type);
            }
            expectScope($desc, 'extension', $extName . '|' . $type, $user, $expected);
        }
    }
}

// --- PART 2: synthetic modules ----------------------------------------------------
fwrite(STDOUT, "\nPART 2 — synthetic modules\n\n");

function fakeModule($id, $name, $group, $levels)
{
    $m = new \Modules\Common\Model\Module();
    $m->id = $id;
    $m->name = $name;
    $m->mod_group = $group;
    $m->user_levels = json_encode($levels);
    $m->user_roles = '[]';
    return $m;
}

function registerFake($module)
{
    // Same registration as ExtensionManager::processExtensionInDB().
    ModuleAccessService::getInstance()->setModule($module->name, 'extension', $module);
    ModuleAccessService::getInstance()->setModule(
        $module->name . '|' . $module->mod_group,
        'extension',
        $module
    );
}

// Both types, admin restricted. The user module registers last, as a name-only
// lookup would then see only the user module.
registerFake(fakeModule(990001, 'zz_scope_both', 'admin', array('Admin')));
registerFake(fakeModule(990002, 'zz_scope_both', 'user', array('Admin', 'Manager', 'Employee')));
// User module only.
registerFake(fakeModule(990003, 'zz_scope_user', 'user', array('Admin', 'Manager', 'Employee')));

$employee = scopeUser('Employee');
$admin = scopeUser('Admin');

expectScope('Employee reaches the user module', 'extension', 'zz_scope_both|user', $employee, true);
expectScope('Employee is DENIED the admin module of the same extension', 'extension', 'zz_scope_both|admin', $employee, false);
expectScope('Admin reaches the admin module', 'extension', 'zz_scope_both|admin', $admin, true);
expectScope('Employee reaches a user-only extension', 'extension', 'zz_scope_user|user', $employee, true);
expectScope('Employee is DENIED admin scope of a user-only extension', 'extension', 'zz_scope_user|admin', $employee, false);
expectScope('Admin is DENIED admin scope that does not exist', 'extension', 'zz_scope_user|admin', $admin, false);
expectScope('a name without a type is denied', 'extension', 'zz_scope_user', $employee, false);
expectScope('an unknown type is denied', 'extension', 'zz_scope_user|other', $employee, false);
expectScope('extra segments are denied', 'extension', 'zz_scope_user|user|admin', $employee, false);
expectScope('an unknown extension is denied', 'extension', 'zz_scope_missing|user', $admin, false);

// Restricted levels: the self-service (Employee view) modules are open to every
// logged-in user; other modules need a role that covers them.
$restrictedEmployee = scopeUser('Restricted Employee');
$restrictedAdmin = scopeUser('Restricted Admin');
expectScope('Restricted Employee reaches a self-service module', 'extension', 'zz_scope_both|user', $restrictedEmployee, true);
expectScope('Restricted Employee is DENIED the admin module', 'extension', 'zz_scope_both|admin', $restrictedEmployee, false);
expectScope('Restricted Admin reaches a self-service module', 'extension', 'zz_scope_both|user', $restrictedAdmin, true);
expectScope('Restricted Admin with no matching role is DENIED the admin module', 'extension', 'zz_scope_both|admin', $restrictedAdmin, false);

echo "\n" . str_repeat('=', 64) . "\n";
printf("MODULE SCOPE RESOLVER  PASS=%d  FAIL=%d\n", $pass, $fail);
if ($failures) {
    echo "FAILURES:\n  " . implode("\n  ", $failures) . "\n";
}
echo str_repeat('=', 64) . "\n";

exit($fail > 0 ? 1 : 0);
