<?php
define('CLIENT_PATH',dirname(__FILE__));
include ("config.base.php");
include ("include.common.php");
include("server.includes.inc.php");

if(\Classes\SettingsManager::getInstance()->getSetting('Api: REST Api Enabled') == '1') {

    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(200);
        exit();
    }

    define('REST_API_PATH', '/');

    // Register every route with its access policy (see \Classes\RouteAccess):
    // module routes are limited to the users the module is enabled for, unless
    // a route is explicitly opened to every logged-in user.
    \Classes\RouteAccess::registerApplicationRoutes(
        \Classes\BaseService::getInstance()->getModuleManagers()
    );

    $method = strtoupper($_REQUEST['method']);

    // Global auth gate: every endpoint requires a valid bearer token (or an
    // authenticated session) unless allowlisted in RestApiAuthGate.
    \Classes\RestApiAuthGate::enforce($_GET['url'], $method);

    \Classes\IceRoute::dispatch($_GET['url'], $method);


}else{
    echo "REST Api is not enabled. Please set 'Api: REST Api Enabled' setting to true";
}