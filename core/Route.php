<?php

/**
 * Route
 *
 * Explicit, developer-defined routing layer that sits ALONGSIDE the existing
 * convention-based Router (controllers/<folder>/<file>.php → method-by-segment).
 * Define routes in http/route.php:
 *
 *   Route::get('users', 'AppController@index');
 *   Route::post('users', 'AppController@store');
 *   Route::get('user/{id}', 'AppController@edit');
 *   Route::get('users/id/{id}/date/{date}', 'AppController@showByIdDate', [new AuthToken()]);
 *
 *   Route::group(['prefix' => 'api/inventory', 'middleware' => [new AuthToken()]], function () {
 *       Route::get('items', 'InventoryController@index');       // GET /api/inventory/items
 *       Route::get('items/{id}', 'InventoryController@show');   // GET /api/inventory/items/123
 *       Route::post('items', 'InventoryController@store');      // POST /api/inventory/items
 *   });
 *
 * 'Controller@method' resolves to  controllers/Controller.php  containing a
 * class literally named `Controller` (folders allowed: 'Inventory/ItemsController@index'
 * → controllers/Inventory/ItemsController.php). This is a different naming
 * convention than the legacy Router: here you write the FULL class name
 * (including "Controller") yourself, matching the file 1:1.
 *
 * index.php should try Route::dispatch() first; if it returns false, no
 * explicit route matched and the legacy Router::dispatch() convention
 * fallback should run instead.
 */
class Route
{
    /** @var array Compiled route definitions */
    private static $routes = array();

    /** @var array Stack of active group attributes (prefix / middleware) while a group() closure runs */
    private static $groupStack = array();

    // ── Registration ─────────────────────────────────────────────────────────

    public static function get($uri, $action, array $middleware = array())
    {
        self::add(array('GET'), $uri, $action, $middleware);
    }

    public static function post($uri, $action, array $middleware = array())
    {
        self::add(array('POST'), $uri, $action, $middleware);
    }

    public static function put($uri, $action, array $middleware = array())
    {
        self::add(array('PUT'), $uri, $action, $middleware);
    }

    public static function patch($uri, $action, array $middleware = array())
    {
        self::add(array('PATCH'), $uri, $action, $middleware);
    }

    public static function delete($uri, $action, array $middleware = array())
    {
        self::add(array('DELETE'), $uri, $action, $middleware);
    }

    /** Match any of GET/POST/PUT/PATCH/DELETE */
    public static function any($uri, $action, array $middleware = array())
    {
        self::add(array('GET', 'POST', 'PUT', 'PATCH', 'DELETE'), $uri, $action, $middleware);
    }

    /** Match an explicit list of methods for one route */
    public static function match(array $methods, $uri, $action, array $middleware = array())
    {
        self::add(array_map('strtoupper', $methods), $uri, $action, $middleware);
    }

    /**
     * Group routes under a shared prefix and/or middleware stack. Groups can nest.
     *   Route::group(['prefix' => 'api/inventory', 'middleware' => [new AuthToken()]], function () {
     *       Route::get('items', 'InventoryController@index');
     *   });
     */
    public static function group(array $attributes, $callback)
    {
        self::$groupStack[] = $attributes;
        call_user_func($callback);
        array_pop(self::$groupStack);
    }

    private static function add(array $methods, $uri, $action, array $middleware)
    {
        list($prefix, $groupMiddleware) = self::currentGroupSettings();

        $uri = trim(trim($prefix, '/') . '/' . trim($uri, '/'), '/');
        if ($uri === '') {
            $uri = '/';
        }

        self::$routes[] = array(
            'methods'    => $methods,
            'uri'        => $uri,
            'pattern'    => self::compilePattern($uri),
            'action'     => $action,
            'middleware' => array_merge($groupMiddleware, $middleware),
        );
    }

    private static function currentGroupSettings()
    {
        $prefix     = '';
        $middleware = array();

        foreach (self::$groupStack as $group) {
            if (!empty($group['prefix'])) {
                $prefix = trim($prefix . '/' . trim($group['prefix'], '/'), '/');
            }
            if (!empty($group['middleware'])) {
                $middleware = array_merge($middleware, $group['middleware']);
            }
        }

        return array($prefix, $middleware);
    }

    /** {id} → named capture group; {id?} → optional named capture group */
    private static function compilePattern($uri)
    {
        $pattern = preg_replace('#\{([a-zA-Z_][a-zA-Z0-9_]*)\?\}#', '(?:(?P<$1>[^/]+))?', $uri);
        $pattern = preg_replace('#\{([a-zA-Z_][a-zA-Z0-9_]*)\}#', '(?P<$1>[^/]+)', $pattern);
        return '#^' . $pattern . '$#';
    }

    // ── Dispatch ─────────────────────────────────────────────────────────────

    /**
     * Try to match & run a defined route.
     *
     * @return bool  true  if a route matched and fully handled the request
     *               false if nothing matched — caller should fall back to
     *                     the legacy Router for convention-based dispatch.
     */
    public static function dispatch(Request $request, Response $response, $controllerDir)
    {
        self::cors();

        $uri    = self::currentUri();
        $method = strtoupper($request->method());

        $matched              = null;
        $params               = array();
        $uriMatchedOtherVerb  = false;

        foreach (self::$routes as $route) {
            if (!preg_match($route['pattern'], $uri, $m)) {
                continue;
            }
            if (!in_array($method, $route['methods'], true)) {
                $uriMatchedOtherVerb = true;
                continue;
            }
            $matched = $route;
            foreach ($m as $key => $value) {
                if (is_string($key) && $value !== '') {
                    $params[$key] = $value;
                }
            }
            break;
        }

        if ($matched === null) {
            if ($uriMatchedOtherVerb) {
                $response->send(array('status' => 405, 'error' => 'Method Not Allowed'), 405);
            }
            return false; // no explicit route — let the legacy Router try convention-based matching
        }

        $request->setParams($params);

        foreach ($matched['middleware'] as $mw) {
            if (!($mw instanceof RouteMiddleware)) {
                throw new RuntimeException('Route middleware must implement RouteMiddleware (' . get_class($mw) . ' does not).');
            }
            $mw->handle($request, $response);
        }

        self::runAction($matched['action'], $request, $response, $controllerDir);
        return true;
    }

    private static function runAction($action, Request $request, Response $response, $controllerDir)
    {
        if (strpos($action, '@') === false) {
            throw new RuntimeException("Route action [{$action}] must be in 'Controller@method' form.");
        }

        list($controllerName, $methodName) = explode('@', $action, 2);

        $relativePath = str_replace('\\', '/', $controllerName) . '.php';
        $filePath     = rtrim($controllerDir, '/') . '/' . $relativePath;

        if (!file_exists($filePath)) {
            $response->send(array('status' => 500, 'error' => "Controller file not found: controllers/{$relativePath}"), 500);
        }
        require_once $filePath;

        $className = basename($controllerName);
        if (!class_exists($className)) {
            $response->send(array('status' => 500, 'error' => "Controller class [{$className}] not found in controllers/{$relativePath}"), 500);
        }

        $controller = new $className();

        if (method_exists($controller, 'boot')) {
            $controller->boot();
        }

        if (!method_exists($controller, $methodName)) {
            $response->send(array('status' => 404, 'error' => "Method [{$methodName}] not found in [{$className}]"), 404);
        }

        try {
            $controller->$methodName($request, $response);
        } catch (ValidationException $e) {
            $response->send(array('status' => 422, 'errors' => $e->getErrors()), 422);
        } catch (Exception $e) {
            $response->send(array('status' => 500, 'error' => $e->getMessage()), 500);
        }
    }

    private static function currentUri()
    {
        $raw = isset($_REQUEST['x']) ? $_REQUEST['x'] : '/';
        $uri = trim($raw, '/');
        return $uri === '' ? '/' : $uri;
    }

    private static function cors()
    {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, X-Auth-Token, Origin, Authorization');
        header('Access-Control-Allow-Credentials: true');

        if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
            if (function_exists('http_response_code')) {
                http_response_code(200);
            } else {
                header('HTTP/1.1 200 OK');
            }
            exit;
        }
    }

    /** Introspection helper — handy for a future `php console.php route:list` */
    public static function all()
    {
        return self::$routes;
    }
}
