<?php
/**
 * Created by PhpStorm.
 * User: Thilina
 * Date: 8/20/17
 * Time: 7:36 AM
 */

namespace Settings\Admin\Api;

use Classes\AbstractModuleManager;
use Classes\SystemTasks\SystemTasksService;
use Settings\Rest\SettingsRestEndPoint;

class SettingsAdminManager extends AbstractModuleManager
{

    public function initialize()
    {
        SystemTasksService::getInstance()->registerTaskCreator((new SettingTaskCreator()));
    }

    public function initializeUserClasses()
    {
    }

    public function initializeFieldMappings()
    {
    }

    public function initializeDatabaseErrorMappings()
    {
    }

    public function setupModuleClassDefinitions()
    {

        //This is a fixed module, store model classes in Models.inc.php
    }

    public function getInitializer()
    {
        return new SettingsInitialize();
    }

    public function setupRestEndPoints()
    {
        // The few display settings every user's app needs. Saving stays limited to this module's users.
        \Classes\RouteAccess::anyUser(function () {
            \Classes\Macaw::get(
                REST_API_PATH.'settings',
                function () {
                    $restEndPoint = new SettingsRestEndPoint();
                    $restEndPoint->process('getMobileSettings', []);
                }
            );
        });

        \Classes\Macaw::post(
            REST_API_PATH.'settings/save',
            function () {
                $restEndPoint = new SettingsRestEndPoint();
                // Allow session-based auth for admin UI calls
                // The save method will check for session user if token auth fails
                $restEndPoint->process('save', [], false);
            }
        );
    }
}
