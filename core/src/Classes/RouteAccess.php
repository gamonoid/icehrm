<?php

namespace Classes;

/**
 * RouteAccess — who may call a REST route.
 *
 * Every REST route gets an access policy at the moment it is registered, and
 * RestApiAuthGate enforces it before the route's handler runs. The policy is
 * decided by where the route is registered, so a handler never has to remember
 * to check the caller's user level:
 *
 *   - A route registered by a module (setupRestEndPoints) belongs to that module
 *     and may only be called by users the module is enabled for — the same
 *     user_levels / user_roles rule that decides whether the module shows in the
 *     menu. A route in an Admin-only module is Admin-only by default. A module
 *     in the Employee view (its user_levels include Employee) is open to every
 *     logged-in user, as that view is.
 *
 *   - A route that every logged-in user may call must say so, by registering
 *     inside RouteAccess::anyUser(). This is for routes in a module that is not
 *     open to everyone (e.g. "employees/me" in the admin Employees module). Such a
 *     route's handler is responsible for its own ownership checks.
 *
 *   - A route registered outside both has no policy and is refused.
 *
 * The default is the restrictive one: forgetting to declare anything leaves a
 * route limited to its module's users, never open to everyone.
 */
class RouteAccess
{
    const TYPE_ANY_USER = 'any-user';
    const TYPE_MODULE = 'module';
    const TYPE_NONE = 'none';

    /** @var array|null ['group' => 'admin'|'user', 'name' => string] */
    private static $module = null;

    /** @var int Depth of nested anyUser() calls. */
    private static $anyUserDepth = 0;

    /**
     * Register a module's routes. Routes registered by $register belong to the
     * module and inherit its access, unless they are wrapped in anyUser().
     *
     * @param AbstractModuleManager $moduleManager
     * @param callable $register
     */
    public static function forModule($moduleManager, callable $register)
    {
        $previous = self::$module;
        self::$module = self::describeModule($moduleManager);
        try {
            $register();
        } finally {
            self::$module = $previous;
        }
    }

    /**
     * Routes registered by $register may be called by every logged-in user.
     * Their handlers must do their own ownership checks.
     */
    public static function anyUser(callable $register)
    {
        self::$anyUserDepth++;
        try {
            $register();
        } finally {
            self::$anyUserDepth--;
        }
    }

    /**
     * Register the application's REST routes: the app-shell routes and every
     * module's routes, each with its access policy. Shared by both API entry
     * points (api-rest.php and api-url-based.php) so they cannot drift apart.
     *
     * @param AbstractModuleManager[] $moduleManagers
     */
    public static function registerApplicationRoutes($moduleManagers)
    {
        // The app-shell routes serve every logged-in user; each handler returns
        // only what the caller may see.
        self::anyUser(function () {
            Macaw::get(REST_API_PATH . 'echo', function () {
                echo "Echo " . rand();
            });
            require APP_BASE_PATH . 'appshell-routes.php';
        });

        foreach ($moduleManagers as $moduleManager) {
            self::forModule($moduleManager, function () use ($moduleManager) {
                $moduleManager->setupRestEndPoints();
            });
        }
    }

    /**
     * The policy for a route being registered right now.
     *
     * @return array
     */
    public static function current()
    {
        if (self::$anyUserDepth > 0) {
            return array('type' => self::TYPE_ANY_USER);
        }
        if (self::$module !== null) {
            return array(
                'type' => self::TYPE_MODULE,
                'group' => self::$module['group'],
                'name' => self::$module['name'],
            );
        }
        return array('type' => self::TYPE_NONE);
    }

    /**
     * May $user call a route with this policy?
     *
     * @param array|null $policy
     * @param object|null $user
     * @return bool
     */
    public static function allows($policy, $user)
    {
        if (empty($user) || empty($user->id) || empty($policy) || empty($policy['type'])) {
            return false;
        }

        if ($policy['type'] === self::TYPE_ANY_USER) {
            return true;
        }

        if ($policy['type'] === self::TYPE_MODULE) {
            try {
                $service = ModuleAccessService::getInstance();
                $module = $service->getModule($policy['name'], $policy['group']);
                if (empty($module) || empty($module->id)) {
                    return false;
                }
                // The module is enabled for the user, or it is one of the
                // self-service modules every logged-in user has (the Employee
                // view) — which includes users at a restricted level.
                return $service->mayUserOpenModule($module->id, $user);
            } catch (\Throwable $e) {
                return false;
            }
        }

        return false;
    }

    /**
     * A short, stable description of a policy, e.g. "any-user" or
     * "module:admin/employees". Used by the route access test.
     *
     * @param array|null $policy
     * @return string
     */
    public static function describe($policy)
    {
        if (empty($policy) || empty($policy['type'])) {
            return self::TYPE_NONE;
        }
        if ($policy['type'] === self::TYPE_MODULE) {
            return 'module:' . $policy['group'] . '/' . $policy['name'];
        }
        return $policy['type'];
    }

    /**
     * @param AbstractModuleManager $moduleManager
     * @return array|null
     */
    private static function describeModule($moduleManager)
    {
        $moduleObject = $moduleManager->getModuleObject();
        $name = is_array($moduleObject) && isset($moduleObject['name']) ? $moduleObject['name'] : null;
        if (empty($name)) {
            return array('group' => 'unknown', 'name' => get_class($moduleManager));
        }

        // Core user modules are typed "modules"; the Modules table calls that group "user".
        $group = $moduleManager->getModuleType() === 'admin' ? 'admin' : 'user';

        return array('group' => $group, 'name' => $name);
    }
}
