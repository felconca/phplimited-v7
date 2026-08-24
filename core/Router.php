<?php

class Router
{
    // Remove typed properties for PHP 5.6–7.4 compatibility
    private $request;
    private $response;

    /** Base directory where versioned folders live  e.g. controllers/ */
    private $controllerDir;

    public function __construct($request, $response, $controllerDir)
    {
        $this->request       = $request;
        $this->response      = $response;
        $this->controllerDir = rtrim($controllerDir, '/');
    }

    /**
     * Resolve and dispatch the incoming request.
     *
     * URL shape (via .htaccess  ?x=<path>):
     *
     *   Both styles work and can be mixed freely:
     *
     *   WITH .php in the URL (explicit file):
     *     /api/v1/auth/login.php             → controllers/v1/auth/login.php   → index()
     *     /api/v1/auth/login.php/register    → controllers/v1/auth/login.php   → register()
     *     /api/v1/auth/login.php/reset?t=x   → controllers/v1/auth/login.php   → reset()
     *
     *   WITHOUT .php (implicit, router finds the file):
     *     /api/v1/auth/login                 → controllers/v1/auth/login.php   → index()
     *     /api/v1/auth/login/register        → controllers/v1/auth/login.php   → register()
     *     /api/v1/orders/create?ex=1&o=2     → controllers/v1/orders/create.php → index()  (or create())
     *
     *   The version segment (v1, v2 …) is just a folder — add as many as you need.
     *   Query-string params always work on any URL shape.
     */
    public function dispatch()
    {
        $this->cors();

        // Use isset for null coalesce to support PHP 5.6–7.0
        $raw = isset($_REQUEST['x']) ? $_REQUEST['x'] : '/';
        $segments = $this->parseSegments($raw);

        // ── Strategy 1: explicit .php in the URL ─────────────────────────────
        // Find the segment that ends with .php, resolve that file, rest = method.
        foreach ($segments as $i => $seg) {
            // str_ends_with() not available < PHP 8, use substr()
            if (substr(strtolower($seg), -4) === '.php') {
                // Build path up to and including this segment
                $filePath = $this->controllerDir
                    . '/' . implode('/', array_slice($segments, 0, $i + 1));

                if (file_exists($filePath)) {
                    $method = isset($segments[$i + 1]) ? $segments[$i + 1] : 'index';
                    $extra  = array_slice($segments, $i + 2);
                    $this->load($filePath, $method, $extra);
                    return;
                }
            }
        }

        // ── Strategy 2: implicit — walk from deepest to shallowest ───────────
        // Try  controllers/<seg1>/.../<segN>.php  with method = next segment.
        for ($split = count($segments); $split >= 1; $split--) {
            $filePath = $this->controllerDir
                . '/' . implode('/', array_slice($segments, 0, $split))
                . '.php';

            if (file_exists($filePath)) {
                $method = isset($segments[$split]) ? $segments[$split] : 'index';
                $extra  = array_slice($segments, $split + 1);
                $this->load($filePath, $method, $extra);
                return;
            }
        }

        $this->response->send(array('status' => 404, 'error' => 'Endpoint not found'), 404);
    }

    // ── Internal helpers ─────────────────────────────────────────────────────

    private function load($filePath, $methodName, $extra)
    {
        require_once $filePath;

        // Class name derived from the bare filename (no .php), StudlyCase + Controller
        // e.g.  login.php  →  LoginController
        //       user_profile.php  →  UserProfileController
        $className = $this->toStudly(basename($filePath, '.php')) . 'Controller';

        if (!class_exists($className)) {
            $this->response->send(array(
                'status' => 500,
                'error'  => "Controller class [{$className}] not found in " . basename($filePath),
            ), 500);
        }

        // Extra URL segments after the method become positional params:
        //   /v1/auth/login.php/reset/abc123  →  param0 = abc123
        $params = array();
        foreach ($extra as $i => $seg) {
            $params["param{$i}"] = $seg;
        }
        $this->request->setParams($params);

        $controller = new $className();

        if (method_exists($controller, 'boot')) {
            $controller->boot();
        }

        // Accept both camelCase and the raw segment casing
        $method = lcfirst($this->toStudly($methodName));
        if (!method_exists($controller, $method)) {
            $method = $methodName;
        }

        if (!method_exists($controller, $method)) {
            $this->response->send(array(
                'status' => 404,
                'error'  => "Method [{$method}] not found in [{$className}]",
            ), 404);
        }

        try {
            $controller->$method($this->request, $this->response);
        } catch (ValidationException $e) {
            $this->response->send(array('status' => 422, 'errors' => $e->getErrors()), 422);
        } catch (Exception $e) {
            // For PHP < 7, Throwable not available, use Exception
            $this->response->send(array('status' => 500, 'error' => $e->getMessage()), 500);
        }
    }

    private function parseSegments($raw)
    {
        $path = trim($raw, '/');
        if ($path === '') return array('index');

        // fn() arrow functions not available, so use normal closure
        return array_values(
            array_filter(
                explode('/', $path),
                function ($s) {
                    return $s !== '';
                }
            )
        );
    }

    private function toStudly($value)
    {
        // Strip .php suffix before converting so  login.php → Login not LoginPhp
        $value = preg_replace('/\.php$/i', '', $value);
        return str_replace(' ', '', ucwords(str_replace(array('-', '_'), ' ', $value)));
    }

    private function cors()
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
}
