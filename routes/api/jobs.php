<?php

use App\Domains\Companie\Http\Controllers\Api\JobsController;
use App\Domains\Social\Http\Middleware\EnsureCanSpeak;
use App\Domains\Social\Http\Middleware\EnsureVerifiedContributor;

/**
 * All route names are prefixed with 'api.jobs'.
 *
 * 職缺相關功能
 */
Route::group([
    'prefix' => 'jobs',
    'middleware' => ['auth', EnsureVerifiedContributor::class, EnsureCanSpeak::class],
    'as' => 'jobs.',
    'namespace' => 'Jobs',
], function () {
    Route::post('/', [JobsController::class, 'store'])->name('store');
});
