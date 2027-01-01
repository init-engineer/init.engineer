<?php

use App\Domains\Social\Http\Controllers\Backend\ModerationController;
use Illuminate\Support\Facades\Route;

Route::prefix('social/moderation')->name('social.moderation.')
    ->middleware([config('boilerplate.access.middleware.confirm'), 'role:' . config('boilerplate.access.role.social_admin')])
    ->controller(ModerationController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/sources', 'sources')->name('sources');
        Route::post('/sources', 'classify')->name('classify');
        Route::get('/{case}', 'show')->whereNumber('case')->name('show');
        Route::post('/{case}', 'decide')->whereNumber('case')->name('decide');
        Route::post('/actions/{action}', 'resolve')->whereNumber('action')->name('resolve');
    });
