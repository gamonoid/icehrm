<?php
/**
 * Created by PhpStorm.
 * User: Thilina
 * Date: 8/19/17
 * Time: 2:36 PM
 */

namespace Leaves\Common\Model;

use Classes\ModuleAccess;
use Model\BaseModel;

class EmployeeLeaveLog extends BaseModel
{
    public $table = 'EmployeeLeaveLog';
    public function getAdminAccess()
    {
        return array("get","element","add","save","delete");
    }

    public function getManagerAccess()
    {
        return array("get","element","add","save","delete");
    }

    /**
     * No generic access for employees. These rows have no employee column of their
     * own (they hang off a leave request), so a generic list cannot be limited to
     * the caller's leave and would return every employee's. Employees read them
     * through the leave actions, which check whose leave it is.
     */
    public function getUserAccess()
    {
        return array();
    }

    public function getUserOnlyMeAccess()
    {
        return array("element","delete");
    }

    public function getModuleAccess()
    {
        return [
            new ModuleAccess('leaves', 'admin'),
            new ModuleAccess('leaves', 'user'),
        ];
    }
}
