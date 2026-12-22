<?php

namespace Employees\Rest;

use Classes\Data\Query\DataQuery;
use Classes\Data\Query\Filter;
use Classes\IceResponse;
use Classes\RestEndPoint;
use Qualifications\Common\Model\Certification;
use Qualifications\Common\Model\EmployeeCertification;
use Qualifications\Common\Model\EmployeeEducation;
use Qualifications\Common\Model\EmployeeLanguage;
use Qualifications\Common\Model\Language;
use Users\Common\Model\User;

class EmployeeLanguageRestEndpoint extends RestEndPoint
{
    public function getModelObject($id)
    {
        $obj = new EmployeeLanguage();
        $obj->Load("id = ?", array($id));
        return $obj;
    }

    public function listAll(User $user, $parameter = null)
    {
        // Ownership gate. $parameter is the employee id straight from the URL; without
        // this any authenticated employee could read a colleague's records by changing it
        // (finding 2.9 / gamonoid/icehrm#375). checkBasicPermissions allows Admin, a Manager
        // over their own subordinates, and an Employee only for themselves - the same guard
        // already used by EmployeeRestEndPoint::setEmployeeStatusMessage and the attendance
        // endpoints.
        $permissionResponse = $this->checkBasicPermissions($user, $parameter);
        if ($permissionResponse->getStatus() !== IceResponse::SUCCESS) {
            return $permissionResponse;
        }

        $query = new DataQuery('EmployeeLanguage');
        $query->addFilter(new Filter('employee', $parameter));
        $mapping = <<<JSON
{
  "language_id": [ "Language", "id", "description" ],
  "employee": [ "Employee", "id", "first_name+last_name" ]
}
JSON;
        $query->setFieldMapping($mapping);

        $limit = self::DEFAULT_LIMIT;
        if (isset($_GET['limit']) && intval($_GET['limit']) > 0) {
            $limit = intval($_GET['limit']);
        }
        $query->setLength($limit);

        if (!empty($_GET['filters'])) {
            $query->addRequestFilters($_GET['filters']);
        }

        if (isset($_GET['sortField']) && !empty($_GET['sortField'])) {
            $query->setSortColumn($_GET['sortField']);
            $query->setSortingEnabled(true);
            $query->setSortOrder(
                empty($_GET['sortOrder']) || $_GET['sortOrder'] === 'ascend' ? 'ASC' : 'DESC'
            );
        }

        return $this->listByQuery($query);
    }
}
