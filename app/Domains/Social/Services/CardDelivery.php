<?php

namespace App\Domains\Social\Services;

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
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

final class CardDelivery
{
    private const JOBS = [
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
        return in_array(PlatformDispatch::Accepted, $this->scheduleResults($cardId, $action, $platformId), true);
    }

    /** @return array<int, PlatformDispatch> Platform IDs with an eligible delivery attempt. */
    public function scheduleResults(int $cardId, string $action, ?int $platformId = null): array
    {
        $card = $this->eligible($cardId, $action);
        if (!$card) {
            return [];
        }

        $platforms = Platform::active()->where('action', $action)
            ->when($platformId !== null, fn ($q) => $q->whereKey($platformId))->get();
        $results = [];
        foreach ($platforms as $platform) {
            $job = self::JOBS[$platform->type] ?? null;
            if (!$job || !(new PostDelivery($card, $platform))->available()) {
                continue;
            }

            // PendingDispatch silently discards duplicates in its destructor. Acquire
            // the same lock explicitly so callers know whether a job was accepted.
            $command = (new $job($card, $platform))->onQueue('highest');
            $lock = app(UniqueLock::class);
            if (!$lock->acquire($command)) {
                $results[$platform->id] = PlatformDispatch::Locked;
                continue;
            }

            $reason = 'queue_refused';
            try {
                $queue = Queue::connection();
                $result = $queue instanceof \Illuminate\Queue\NullQueue
                    ? false : app(Dispatcher::class)->dispatch($command);
                if ($result !== false) {
                    if (!$queue instanceof SyncQueue
                        || PlatformCards::where('card_id', $cardId)->where('platform_id', $platform->id)->exists()) {
                        $results[$platform->id] = PlatformDispatch::Accepted;
                        continue;
                    }
                    $reason = 'sync_unconfirmed';
                }
            } catch (\Throwable $e) {
                // Provider and SQL exception messages may contain credentials or payloads.
                $reason = $e::class;
            }

            $lock->release($command);
            $results[$platform->id] = PlatformDispatch::Failed;
            Log::warning('Platform dispatch failed', [
                'card_id' => $cardId, 'platform_id' => $platform->id, 'action' => $action, 'reason' => $reason,
            ]);
        }

        return $results;
    }

    public function history(int $cardId): \Illuminate\Support\Collection
    {
        $claims = DB::table('social_delivery_claims')->where('purpose', 'post')
            ->where('card_id', $cardId)->get()->keyBy('platform_id');
        $links = PlatformCards::withTrashed()->where('card_id', $cardId)
            ->whereIn('platform_type', array_keys(self::JOBS))->whereNotNull('platform_string_id')->pluck('platform_id');

        return $claims->keys()->merge($links)->unique()->map(function ($id) use ($claims, $links) {
            $claim = $claims->get($id);

            return [
                'platform' => $id,
                'status' => $links->contains($id) ? 'sent' : $claim->status,
                'http' => $claim?->http_status,
                'attempts' => $claim?->status ? $claim->attempts : null,
                'retry' => $claim?->retry_at ? \Carbon\Carbon::createFromTimestamp($claim->retry_at, 'Asia/Taipei')->toDateTimeString() : null,
            ];
        });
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

        return is_array($platform->config) && $platform->type === $type && $current
            && $current->deliveryConfig() === $platform->deliveryConfig()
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
            if (!$current || !$current->hasSamePublicationAs($card)) {
                return false;
            }
            if ($platform) {
                $destination = Platform::active()->lockForUpdate()->find($platform->id);
                if (!$destination || $destination->action !== $platform->action || $destination->type !== $platform->type
                    || $destination->deliveryConfig() === null || $destination->deliveryConfig() !== $platform->deliveryConfig()) {
                    return false;
                }
                if ($link) {
                    $post = PlatformCards::where('active', true)->lockForUpdate()->find($link->id);
                    if (!$post || $post->card_id !== $card->id || $post->platform_id !== $platform->id
                        || $post->platform_type !== $platform->type || $post->platform_string_id !== $link->platform_string_id) {
                        return false;
                    }
                } elseif ($purpose !== 'post' && $this->alreadySent($card->id, $platform->id)) {
                    return false;
                }
            }
            if (!$this->eligible($card->id, $platform?->action ?? Platform::ACTION_PUBLISH)) {
                return false;
            }

            if ($platform && !$link && $purpose === 'post') {
                return (new PostDelivery($current, $destination))->begin();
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
