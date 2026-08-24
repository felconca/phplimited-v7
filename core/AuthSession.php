<?php

/**
 * AuthSession
 *
 * Route middleware for classic PHP-session based auth (separate from the
 * JWT cookie flow in AuthToken). Requires $_SESSION[$key] to be set.
 *
 *   Route::get('index', 'AppController@index', [new AuthSession('user')]);
 *
 * On success, $_SESSION[$key] is available in the controller via:
 *   $request->user()               // same as $request->attribute('user')
 */
class AuthSession implements RouteMiddleware
{
    private $key;

    public function __construct($key = 'user')
    {
        $this->key = $key;
    }

    public function handle(Request $request, Response $response)
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }

        if (empty($_SESSION[$this->key])) {
            $response->send(array('status' => 401, 'error' => 'Unauthorized: no active session'), 401);
        }

        $request->setAttribute('user', $_SESSION[$this->key]);
    }
}
