<?php

use Illuminate\Http\Request;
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
| RS1/RS3/RS4/RS7/RS8: the old /api/... routes that lived here (public downloads of
| contracts, bonds and orders, config/set-bank-cashbox-value, get-document, ...) were
| not used by the frontend and are removed. All API routes belong in routes/api.php.
|
*/

Route::get('/', function () {
    return view('welcome');
});

// SPA fallback only — never swallow /api/* (those belong in routes/api.php)
Route::get('/{vue_capture?}', function (Request $request) {
    if ($request->is('api') || $request->is('api/*')) {
        return response()->json(['message' => 'API route not found'], 404);
    }

    return view('welcome');
})->where('vue_capture', '[\/\w\.-]*');
