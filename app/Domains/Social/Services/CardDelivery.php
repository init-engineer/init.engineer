<?php

namespace App\Domains\Social\Services;

use App\Domains\Social\Jobs\Publish\BskyPublishJob;
use App\Domains\Social\Jobs\Publish\DiscordPublishJob;
use App\Domains\Social\Jobs\Publish\FacebookPublishJob;
use App\Domains\Social\Jobs\Publish\PlurkPublishJob;
use App\Domains\Social\Jobs\Publish\TelegramPublishJob;
use App\Domains\Social\Jobs\Publish\TumblrPublishJob;
use App\Domains\Social\Jobs\Publish\TwitterPublishJob;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Platform;
use App\Domains\Social\Models\PlatformCards;
use App\Domains\Social\Services\Moderation\ModerationGate;
use Illuminate\Support\Facades\DB;

final class CardDelivery
{
    private const JOBS = [
        Platform::TYPE_BSKY => BskyPublishJob::class,
        Platform::TYPE_DISCORD => DiscordPublishJob::class,
        Platform::TYPE_FACEBOOK => FacebookPublishJob::class,
        Platform::TYPE_PLURK => PlurkPublishJob::class,
        Platform::TYPE_TELEGRAM => TelegramPublishJob::class,
        Platform::TYPE_TUMBLR => TumblrPublishJob::class,
        Platform::TYPE_TWITTER => TwitterPublishJob::class,
    ];

    public function __construct(private ModerationGate $gate)
    {
    }

    public function eligible(int $id, string $action): ?Cards
    {
        $card = Cards::find($id);
        if (!$card || !$card->canBePublished()) {
            return null;
        }

        $allowed = match ($action) {
            Platform::ACTION_NOTIFICATION => $this->gate->mayNotify($card),
            Platform::ACTION_PUBLISH => $this->gate->mayPublish($card),
            default => false,
        };

        return $allowed ? $card : null;
    }

    public function schedule(int $cardId, string $action, ?int $platformId = null): bool
    {
        $card = $this->eligible($cardId, $action);
        if (!$card) {
            return false;
        }

        $platforms = Platform::active()->where('action', $action)
            ->when($platformId !== null, fn ($q) => $q->whereKey($platformId))->get();
        $scheduled = false;
        foreach ($platforms as $platform) {
            $job = self::JOBS[$platform->type] ?? null;
            if ($job && !$this->alreadySent($cardId, $platform->id)) {
                dispatch(new $job($card, $platform))->onQueue('highest');
                $scheduled = true;
            }
        }

        return $scheduled;
    }

    public function alreadySent(int $cardId, int $platformId): bool
    {
        $key = ['card_id' => $cardId, 'platform_id' => $platformId];

        return PlatformCards::withTrashed()->where($key)->exists()
            || DB::table('social_delivery_claims')->where($key + ['purpose' => 'post'])->exists();
    }

    public function matchesJob(string $job, Platform $platform): bool
    {
        return (self::JOBS[$platform->type] ?? null) === $job;
    }

    public function mayFetch(Platform $platform, PlatformCards $link, string $type): bool
    {
        $current = Platform::active()->where('type', $type)->where('action', Platform::ACTION_PUBLISH)
            ->find($platform->id);

        return $platform->type === $type && $current && $current->config === $platform->config
            && PlatformCards::whereKey($link->id)->where('active', true)->where('platform_id', $platform->id)
                ->where('platform_type', $type)->where('card_id', $link->card_id)
                ->where('platform_string_id', $link->platform_string_id)->exists()
            && $this->eligible($link->card_id, Platform::ACTION_PUBLISH);
    }

    /**
     * Commit before the external side effect. A timeout, worker crash or lost
     * acknowledgement must never cause an automatic second submission.
     * Unmatched claims require manual reconciliation with the destination.
     */
    public function claim(Cards $card, ?Platform $platform, string $purpose, ?PlatformCards $link = null): bool
    {
        return DB::transaction(function () use ($card, $platform, $purpose, $link) {
            // Same lock order as edits and approvals. SQLite takes a write lock
            // before the first read. No locks are held during provider requests.
            $current = app(CardsService::class)->lockForReview($card);
            if (!$current || $current->content !== $card->content || $current->picture !== $card->picture) {
                return false;
            }
            if ($platform) {
                $destination = Platform::active()->lockForUpdate()->find($platform->id);
                if (!$destination || $destination->action !== $platform->action || $destination->type !== $platform->type
                    || $destination->config !== $platform->config) {
                    return false;
                }
                if ($link) {
                    $post = PlatformCards::where('active', true)->lockForUpdate()->find($link->id);
                    if (!$post || $post->card_id !== $card->id || $post->platform_id !== $platform->id
                        || $post->platform_type !== $platform->type || $post->platform_string_id !== $link->platform_string_id) {
                        return false;
                    }
                } elseif ($this->alreadySent($card->id, $platform->id)) {
                    return false;
                }
            }
            if (!$this->eligible($card->id, $platform?->action ?? Platform::ACTION_PUBLISH)) {
                return false;
            }

            return DB::table('social_delivery_claims')->insertOrIgnore([
                'card_id' => $card->id,
                'platform_id' => $platform?->id ?? 0,
                'purpose' => $purpose,
                'claimed_at' => now(),
            ]) === 1;
        }, 3);
    }
}
