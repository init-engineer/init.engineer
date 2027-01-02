<?php

use App\Domains\Companie\Http\Controllers\Api\CompaniesController;
use App\Domains\Social\Http\Middleware\EnsureCanSpeak;
use App\Domains\Social\Http\Middleware\EnsureVerifiedContributor;

Route::post('companies', [CompaniesController::class, 'store'])
    ->middleware(['auth', EnsureVerifiedContributor::class, EnsureCanSpeak::class])
    ->name('companies.store');
