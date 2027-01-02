<?php

return [
    // off / observe / enforce. No scheduled escalation.
    'solicitation' => env('SOCIAL_CONTENT_SOLICITATION', 'enforce'),
    'sources' => [
        'domain' => env('SOCIAL_SOURCE_DOMAIN', 'observe'),
        'url' => env('SOCIAL_SOURCE_URL', 'observe'),
        'contact' => env('SOCIAL_SOURCE_CONTACT', 'observe'),
    ],
];
