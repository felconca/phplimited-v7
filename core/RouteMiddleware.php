<?php

/**
 * RouteMiddleware
 *
 * Contract for object-style middleware passed into Route definitions:
 *
 *   Route::get('users/{id}', 'AppController@edit', [new AuthToken()]);
 *
 * handle() runs BEFORE the controller action. To block the request, call
 * $response->send(...) (or any Response shorthand) — that exits the script,
 * exactly like Middleware::auth() / Middleware::role() already do. If handle()
 * returns normally, the request is allowed through to the next middleware /
 * the controller action.
 *
 * Use $request->setAttribute('user', $payload) to hand data (decoded token,
 * session user, etc.) to the controller — read it back with $request->user()
 * or $request->attribute('key').
 */
interface RouteMiddleware
{
    public function handle(Request $request, Response $response);
}
