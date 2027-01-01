<?php

// off / observe / enforce. A trial never escalates on a timer.
return [
    'registration_burst' => env('CHALLENGE_REGISTRATION_BURST', 'observe'),
    'repeated_excess' => env('CHALLENGE_REPEATED_EXCESS', 'observe'),
    'abnormal_resend' => env('CHALLENGE_ABNORMAL_RESEND', 'observe'),
    'first_submission' => env('CHALLENGE_FIRST_SUBMISSION', 'observe'),
];
