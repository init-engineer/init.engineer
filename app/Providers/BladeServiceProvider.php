<?php

namespace App\Providers;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;

class BladeServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Blade::directive('displayDate', static fn ($expression) => "<?php echo e(displayDate($expression)); ?>");
    }
}
