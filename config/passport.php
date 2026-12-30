<?php

return [
    'guard' => 'web',
    'private_key' => env('PASSPORT_PRIVATE_KEY'),
    'public_key' => env('PASSPORT_PUBLIC_KEY'),
    'connection' => env('PASSPORT_CONNECTION'),

    // The original 2016 migrations use this name when bootstrapping a new database.
    'storage' => [
        'database' => ['connection' => env('PASSPORT_CONNECTION')],
    ],
];
