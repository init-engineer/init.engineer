<?php

// off／observe／enforce。每項獨立，沒有自動切換日期。
return [
    'new_account_seconds' => 86400,
    'receipt_seconds' => 600,
    'similarity' => 0.78,

    'rules' => [
        'post_hour' => ['mode' => env('POSTING_POST_HOUR', 'observe'), 'limit' => 5, 'seconds' => 3600],
        'post_day' => ['mode' => env('POSTING_POST_DAY', 'observe'), 'limit' => 15, 'seconds' => 86400],
        'comment_window' => ['mode' => env('POSTING_COMMENT_WINDOW', 'observe'), 'limit' => 15, 'seconds' => 300],
        'comment_gap' => ['mode' => env('POSTING_COMMENT_GAP', 'observe'), 'limit' => 1, 'seconds' => 5],
        'resend_hour' => ['mode' => env('POSTING_RESEND_HOUR', 'observe'), 'limit' => 3, 'seconds' => 3600],

        'new_post_hour' => ['mode' => env('POSTING_NEW_POST_HOUR', 'observe'), 'limit' => 2, 'seconds' => 3600],
        'new_post_day' => ['mode' => env('POSTING_NEW_POST_DAY', 'observe'), 'limit' => 5, 'seconds' => 86400],
        'new_comment_window' => ['mode' => env('POSTING_NEW_COMMENT_WINDOW', 'observe'), 'limit' => 5, 'seconds' => 300],
        'new_comment_gap' => ['mode' => env('POSTING_NEW_COMMENT_GAP', 'observe'), 'limit' => 1, 'seconds' => 15],

        'duplicate_comment' => ['mode' => env('POSTING_DUPLICATE_COMMENT', 'observe'), 'seconds' => 30],
        'duplicate_post' => ['mode' => env('POSTING_DUPLICATE_POST', 'observe'), 'seconds' => 30],
        'repeated_destination' => ['mode' => env('POSTING_REPEATED_DESTINATION', 'observe'), 'limit' => 3, 'seconds' => 600],
        'repeated_reply' => ['mode' => env('POSTING_REPEATED_REPLY', 'enforce'), 'limit' => 3, 'seconds' => 600],
        'destination_burst' => ['mode' => env('POSTING_DESTINATION_BURST', 'observe'), 'limit' => 5, 'seconds' => 600],
        'bulk_promotion' => ['mode' => env('POSTING_BULK_PROMOTION', 'observe'), 'limit' => 4],
    ],
];
