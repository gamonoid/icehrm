<?php
/**
 * Helpers for integration tests that call the REST API over HTTP, through the real
 * entry points, router and RestApiAuthGate — the parts an in-process test of
 * BaseService never reaches.
 *
 * The app must be serving HTTP. test/integration/run.sh starts it; the base URL is
 * ICEHRM_TEST_HTTP_BASE, by default the testing stack's own app container.
 */
class RestHttp
{
    /** The exact body RestApiAuthGate sends when a route's policy refuses the caller. */
    const GATE_DENIED_BODY = '{"error":[[{"code":403,"message":"Not allowed"}]]}';

    public static function baseUrl()
    {
        $base = getenv('ICEHRM_TEST_HTTP_BASE');
        if ($base === false || $base === '') {
            $base = 'http://icehrm-testing:8090';
        }
        return rtrim($base, '/');
    }

    /** Is the app answering at all? */
    public static function isReachable()
    {
        list($status) = self::request('GET', '/echo', null, 'path');
        return $status === 200;
    }

    /**
     * A bearer token for a real Users row, issued the way the app issues one.
     *
     * @param int $userId
     * @return string
     */
    public static function tokenFor($userId)
    {
        $user = new \Users\Common\Model\User();
        $user->Load('id = ?', array($userId));
        \Classes\BaseService::getInstance()->setCurrentUser($user);

        return (new \Classes\JwtTokenService())->create();
    }

    /**
     * Call a REST route.
     *
     * @param string      $method GET, POST, PUT or DELETE
     * @param string      $path   e.g. "/employees/me" (a query string is allowed)
     * @param string|null $token  bearer token, or null for an anonymous request
     * @param string      $style  "path" = /app/api/<path> (api-rest.php);
     *                            "url"  = /app/api/index.php?method=&url= (api-url-based.php)
     * @return array [int $status, string $body]
     */
    public static function request($method, $path, $token = null, $style = 'path')
    {
        $query = '';
        if (strpos($path, '?') !== false) {
            list($path, $query) = explode('?', $path, 2);
        }

        if ($style === 'url') {
            $url = self::baseUrl() . '/app/api/index.php?method=' . strtolower($method)
                . '&url=' . rawurlencode($path) . ($query !== '' ? '&' . $query : '');
            $httpMethod = $method === 'GET' ? 'GET' : 'POST';
        } else {
            $url = self::baseUrl() . '/app/api' . $path . ($query !== '' ? '?' . $query : '');
            $httpMethod = $method;
        }

        $headers = array('Accept: application/json');
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_CUSTOMREQUEST => $httpMethod,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_FOLLOWLOCATION => false,
        ));
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return array($status, $body === false ? '' : (string) $body);
    }

    /** Did RestApiAuthGate refuse this response because of the route's policy? */
    public static function deniedByGate($status, $body)
    {
        return $status === 403 && trim($body) === self::GATE_DENIED_BODY;
    }

    /**
     * Turn a route pattern into a concrete path: (:num) becomes $id, (:any) becomes
     * "x", and an alternation such as (approve|reject) becomes its first option.
     */
    public static function concretePath($route, $id)
    {
        $path = '/' . ltrim(str_replace('//', '/', $route), '/');
        $path = str_replace('(:num)', (string) $id, $path);
        $path = str_replace(array('(:any)', '(:all)'), 'x', $path);
        return preg_replace_callback('/\(([^()|]+)\|[^()]*\)/', function ($m) {
            return $m[1];
        }, $path);
    }
}
