<?php

namespace App\Domains\Social\Services\Posting;

use App\Domains\Auth\Models\User;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Exceptions\HttpResponseException;

/** Only for new local cards, comments and replies. An edit is not a new submission. */
final class PostingEligibility
{
    private const WAIT_SECONDS = 168 * 3600;

    public static function availableAt(User $user): ?CarbonImmutable
    {
        // Laravel writes timestamps in the application timezone, not the profile timezone.
        // Validate the raw value before Carbon can normalize an invalid legacy date.
        $raw = $user->getRawOriginal('created_at');
        if (!is_string($raw) || !preg_match('/^[1-9]\d{3}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $raw)) {
            return null;
        }
        $created = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw, new DateTimeZone(config('app.timezone')));
        if (!$created || $created->format('Y-m-d H:i:s') !== $raw || $created->getTimestamp() > now()->timestamp) {
            return null;
        }

        return CarbonImmutable::createFromTimestamp($created->getTimestamp() + self::WAIT_SECONDS, 'Asia/Taipei');
    }

    public static function restriction(User $user): ?array
    {
        $at = self::availableAt($user);
        $remaining = $at ? $at->timestamp - now()->timestamp : null;
        if ($at && $remaining <= 0) {
            return null;
        }

        return [
            'code' => $at ? 'registration_wait' : 'registration_time_unknown',
            'available_at' => $at?->toIso8601String(),
            'remaining_seconds' => $remaining,
            'preserve_input' => true,
            'message' => $at
                ? '註冊滿 7 天後即可投稿、留言和回覆。你可於台灣時間 '.$at->format('Y/m/d H:i:s').' 起送出。'
                : '目前無法確認註冊時間，暫時無法投稿、留言或回覆。請聯絡管理員協助確認。',
        ];
    }

    public static function ensure(User $user): void
    {
        if ($restriction = self::restriction($user)) {
            throw new HttpResponseException(response()->json($restriction, 403, ['Cache-Control' => 'no-store']));
        }
    }
}
