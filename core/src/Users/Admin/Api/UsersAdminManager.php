<?php
namespace Users\Admin\Api;

use Classes\AbstractModuleManager;
use Classes\Macaw;
use Reactions\Rest\ReactionRestEndPoint;
use Users\Common\Model\User;
use Users\Rest\UserRestEndPoint;

class UsersAdminManager extends AbstractModuleManager
{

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

        $this->addModelClass('User');
        $this->addModelClass('UserRole');
    }

    public function getDashboardItemData()
    {
        $data = array();
        $user = new User();
        $data['numberOfUsers'] = $user->Count("1 = 1");
        return $data;
    }

    public function setupRestEndPoints()
    {
        // Login is public (see RestApiAuthGate). Changing your own password and
        // reacting to posts are open to all users.
        \Classes\RouteAccess::anyUser(function () {
            Macaw::post(
                REST_API_PATH.'oauth/token',
                function ($pathParams) {
                    $userRestEndpoint = new UserRestEndPoint();
                    $userRestEndpoint->process('post', $pathParams, false);
                }
            );

    		Macaw::post(
    			REST_API_PATH.'user/password',
    			function () {
    				$userRestEndpoint = new UserRestEndPoint();
    				$userRestEndpoint->process('updatePassword');
    			}
    		);

            // Generic emoji reactions (core/src/Reactions). Registered here because the
            // users module is always loaded, so the routes exist on every install.
            (new ReactionRestEndPoint())->registerEndPoints();
        });
    }
}
