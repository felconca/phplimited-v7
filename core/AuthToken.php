<?php

/**
 * AuthToken
 *
 * Route middleware wrapper around the existing Middleware::auth() / Middleware::role()
 * JWT check (cookie or Authorization: Bearer header — see TokenService).
 *
 *   Route::get('users', 'AppController@index', [new AuthToken()]);          // any valid token
 *   Route::get('users', 'AppController@index', [new AuthToken('admin')]);   // must have role = admin
 *
 * On success, the decoded token payload is available in the controller via:
 *   $request->user()               // same as $request->attribute('user')
 */
class AuthToken implements RouteMiddleware
{
    private $role;

    public function __construct($role = null)
    {
        $this->role = $role;
    }

    public function handle(Request $request, Response $response)
    {
        $payload = $this->role !== null
            ? Middleware::role(array($this->role), $request, $response)
            : Middleware::auth($request, $response);

        $request->setAttribute('user', $payload);
    }
}
