<?php

use Illuminate\Support\Facades\Route;

Route::get('/', [\App\Http\Controllers\DefaultController::class, 'healthz']);
Route::options('/{path}', [\App\Http\Controllers\DefaultController::class, 'cors'])->where('path', '.*');

Route::middleware(['cors'])->group(function () {
    Route::middleware(['auth:repo'])->group(function () {
        Route::get('/simple/', [\App\Http\Controllers\PypiController::class, 'simpleIndex']);
        Route::get('/simple/{package}/', [\App\Http\Controllers\PypiController::class, 'simplePackage'])->where('package', '[a-z0-9][-a-z0-9]*');
        Route::get('/packages/{group}/{name}/{version}/{filename}', [\App\Http\Controllers\PypiController::class, 'downloadPackage']);
    });

    Route::middleware(['auth:token'])->group(function () {
        Route::post('/upload', [\App\Http\Controllers\PypiController::class, 'upload']);
    });
});
