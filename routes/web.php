<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

// Route::get('/welcome', function () {
//     return view('welcome');
// });

//a school's Canvas admin confirming, from the emailed link, that they've enabled ADAPT's sync permissions
//(the link is signed; CanvasSyncAdminController checks it)
Route::match(['get', 'post'], '/canvas-sync/admin-confirm/{ltiRegistration}', 'CanvasSyncAdminController@confirm')
    ->name('canvas-sync.admin-confirm');
