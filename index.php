<?php

/**
 * index.php  –  Entry point (same file the .htaccess already points to)
 *
 * Two routing layers are tried in order, and both share the same core/ classes
 * (Request, Response, Middleware, BaseController, TokenService, ...):
 *
 *   1) EXPLICIT routes  — http/route.php, using Route::get/post/put/delete/group.
 *        Route::get('users/id/{id}/date/{date}', 'AppController@showByIdDate', [new AuthToken()]);
 *
 *   2) CONVENTION routes — the existing controllers/<folder>/<file>.php → method-by-segment
 *      behavior (legacy Router). Runs automatically only if no explicit route matched, so
 *      every endpoint you already have keeps working with zero changes.
 *
 * Query-string params (?ex=1&o=2) → $request->query('ex')
 * Body params (JSON or form)      → $request->input('key') / $request->all()
 * Route/URL segment params        → $request->param('id')
 * Auth payload set by middleware  → $request->user()  /  $request->attribute('key')
 */

// ── Autoload core/ and core/middleware/ classes ──────────────────────────────
// New classes you drop into either folder (a new middleware, a new core helper)
// are picked up automatically — no manual require_once needed.
spl_autoload_register(function ($class) {
    $dirs = array(__DIR__ . '/core', __DIR__ . '/core/middleware');

    // Fast path: filename matches the class name exactly.
    foreach ($dirs as $dir) {
        $path = $dir . '/' . $class . '.php';
        if (file_exists($path)) {
            require_once $path;
            return;
        }
    }

    // Fallback: case-insensitive scan. Linux filesystems are case-sensitive,
    // so a file like core/MiddleWare.php would otherwise never be found for
    // `class Middleware`. Rename the file to match the class exactly
    // (core/Middleware.php) when convenient — this fallback just keeps
    // things working either way.
    foreach ($dirs as $dir) {
        if (!is_dir($dir)) {
            continue;
        }
        foreach (scandir($dir) as $file) {
            if (strcasecmp($file, $class . '.php') === 0) {
                require_once $dir . '/' . $file;
                return;
            }
        }
    }
});

// ── Boot ───────────────────────────────────────────────────────────────────
$request  = new Request();
$response = new Response();

$controllerDir = __DIR__ . '/controllers';

// ── 1) Explicit route table ───────────────────────────────────────────────────
require_once __DIR__ . '/http/route.php'; // registers Route::* definitions for this request

if (Route::dispatch($request, $response, $controllerDir)) {
    exit; // an explicit route matched and fully handled the request
}

// ── 2) Convention-based fallback (unchanged legacy behavior) ─────────────────
$router = new Router($request, $response, $controllerDir);
$router->dispatch();
