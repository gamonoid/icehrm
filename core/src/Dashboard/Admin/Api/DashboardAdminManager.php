<?php
namespace Dashboard\Admin\Api;

use Charts\Admin\Rest\ChartsRestEndpoint;
use Classes\AbstractModuleManager;
use Classes\Macaw;
use Dashboard\Admin\Rest\DashboardRestEndpoint;

class DashboardAdminManager extends AbstractModuleManager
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
    }

    public function setupRestEndPoints()
    {
        // Each user's own tasks and news. The charts below stay limited to this module's users.
        \Classes\RouteAccess::anyUser(function () {
            Macaw::get(
                REST_API_PATH.'tasks',
                function () {
                    $restEndPoint = new DashboardRestEndpoint();
                    $restEndPoint->process('getTaskList');
                }
            );

    		Macaw::get(
    			REST_API_PATH.'can-show-news/(:num)',
    			function ($pathParams) {
    				$restEndPoint = new DashboardRestEndpoint();
    				$restEndPoint->process('canShowNews', $pathParams);
    			}
    		);

    		Macaw::post(
    			REST_API_PATH.'dismiss-news',
    			function () {
    				$restEndPoint = new DashboardRestEndpoint();
    				$restEndPoint->process('dismissNews');
    			}
    		);
        });

		Macaw::get(
			REST_API_PATH.'charts/company-leave-entitlement',
			function () {
				$empRestEndPoint = new ChartsRestEndpoint();
				$empRestEndPoint->process('getCompanyLeaveEntitlement');
			}
		);

		Macaw::get(
			REST_API_PATH.'charts/employee-check-ins',
			function () {
				$empRestEndPoint = new ChartsRestEndpoint();
				$empRestEndPoint->process('getCompanyEmployeeCheckIns');
			}
		);

		Macaw::get(
			REST_API_PATH.'charts/employees-distribution',
			function () {
				$empRestEndPoint = new ChartsRestEndpoint();
				$empRestEndPoint->process('getEmployeeDistribution');
			}
		);
    }
}
