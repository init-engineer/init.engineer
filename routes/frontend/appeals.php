<?php

use App\Domains\Social\Http\Controllers\Frontend\AppealController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->prefix('cards/appeals')->name('social.appeals.')->group(function () {
    Route::get('/', [AppealController::class, 'index'])->name('index');
    Route::post('/{action}', [AppealController::class, 'store'])->whereNumber('action')->name('store');
});
