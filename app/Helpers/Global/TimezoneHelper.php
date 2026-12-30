<?php

use Illuminate\Support\Carbon;

if (! function_exists('displayDate')) {
    function displayDate($date, ?string $format = null): string
    {
        if ($date === null) {
            return '';
        }

        $zone = auth()->user()?->timezone;
        if (! $zone || ! in_array($zone, timezone_identifiers_list(), true)) {
            $zone = config('app.timezone');
        }

        return Carbon::parse($date)->setTimezone($zone)->format($format ?? config('timezone.format'));
    }
}
