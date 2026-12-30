<?php

use Opcodes\LogViewer\Http\Middleware\AuthorizeLogViewer;

$middleware = ['web', 'admin', 'is_super_admin', AuthorizeLogViewer::class];

return [
    'enabled' => env('LOG_VIEWER_ENABLED', true),
    'require_auth_in_production' => true,
    'route_path' => 'admin/log-viewer',
    'middleware' => $middleware,
    'api_middleware' => $middleware,
    'include_files' => ['laravel*.log'],
];
