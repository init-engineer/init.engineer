<?php

namespace App\Providers;

use App\Domains\Auth\Http\Middleware;
use Laravel\Passport\Passport;
use Livewire\Livewire;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

/**
 * Class AppServiceProvider.
 */
class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        // Existing APIs use the session guard. Do not expose OAuth endpoints implicitly.
        Passport::ignoreRoutes();
        Passport::$clientUuids = false;
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        /**
         * Fix for MySQL < 5.7.7 and MariaDB < 10.2.2
         * https://laravel.com/docs/master/migrations#creating-indexes
         *
         * Answer: https://github.com/laravel/framework/issues/27806
         */
        Schema::defaultStringLength(191);

        // Force SSL in production
        if ($this->app->environment() === 'production')
        {
            URL::forceScheme('https');
        }

        Paginator::useBootstrap();

        Livewire::addPersistentMiddleware([
            \App\Http\Middleware\Authenticate::class,
            Middleware\AdminCheck::class,
            Middleware\SuperAdminCheck::class,
            Middleware\UserCheck::class,
            Middleware\UserTypeCheck::class,
            Middleware\PasswordExpires::class,
            Middleware\TwoFactorAuthenticationStatus::class,
            \Illuminate\Auth\Middleware\RequirePassword::class,
            \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
            \Spatie\Permission\Middleware\PermissionMiddleware::class,
            \Spatie\Permission\Middleware\RoleMiddleware::class,
        ]);
    }
}
