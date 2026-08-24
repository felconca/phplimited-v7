<?php

/**
 * http/route.php
 *
 * Explicit route table. Loaded once by index.php on every request, BEFORE
 * the legacy convention-based Router gets a chance to run. If nothing here
 * matches the incoming path + method, index.php falls back automatically —
 * your existing controllers/**.php endpoints keep working untouched.
 *
 * 'Controller@method' resolves to controllers/Controller.php, containing a
 * class literally named `Controller` — write the class name exactly as it
 * appears in the file, folders included:
 *
 *   'AppController@index'                  → controllers/AppController.php
 *   'Inventory/ItemsController@index'      → controllers/Inventory/ItemsController.php
 */

Route::get('users', 'AppController@index');
Route::post('users', 'AppController@store');
Route::put('users', 'AppController@update');
Route::delete('users', 'AppController@delete');
Route::get('user/{id}', 'AppController@edit');

// Route::get('users/{id}', 'AppController@edit', [new AuthToken()]);
Route::get('users/id/{id}/date/{date}', 'AppController@showByIdDate', array(new AuthToken()));

Route::post('index', 'AppController@index', array(new AuthToken()));
Route::get('index', 'AppController@index', array(new AuthSession('user')));
Route::post('index', 'AppController@index', array(new AuthSession('user')));

// Group with prefix
Route::group(array('prefix' => 'api/inventory', 'middleware' => array(new AuthToken())), function () {
    Route::get('items', 'InventoryController@index');      // GET /api/inventory/items
    Route::get('items/{id}', 'InventoryController@show');  // GET /api/inventory/items/123
    Route::post('items', 'InventoryController@store');     // POST /api/inventory/items
});
