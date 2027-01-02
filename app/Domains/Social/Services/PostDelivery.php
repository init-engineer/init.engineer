<?php

namespace App\Domains\Social\Services;

use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Platform;
use App\Domains\Social\Models\PlatformCards;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class PostDelivery
{
    private const MAX_ATTEMPTS = 3;

    public function __construct(private Cards $card, private Platform $platform)
    {
    }

    private function key(): array
    {
        return ['card_id' => $this->card->id, 'platform_id' => $this->platform->id];
    }

    private function claim(): Builder
    {
        return DB::table('social_delivery_claims')->where($this->key() + ['purpose' => 'post']);
    }

    private function revision(): string
    {
        return hash_hmac('sha256', serialize([
            $this->card->model_type, $this->card->model_id, $this->card->content, $this->card->picture,
            $this->card->displayImagePath(), $this->card->adText(),
            $this->platform->action, $this->platform->type, $this->platform->deliveryConfig(),
        ]), config('app.key'));
    }

    /** Only the Plurk invocation that acquired the claim may continue after uploading. */
    public function uploadPending(): bool
    {
        return ! PlatformCards::withTrashed()->where($this->key())->exists()
            && $this->claim()->where('status', 'unknown')->where('revision', $this->revision())->exists();
    }

    public function available(): bool
    {
        if (! is_array($this->platform->config) || PlatformCards::withTrashed()->where($this->key())->exists()) {
            return false;
        }
        $claim = $this->claim()->first();
        if (! $claim) {
            return true;
        }

        // Retries must also respect the automatic catch-up window and quiet hours.
        $days = $this->platform->action === Platform::ACTION_PUBLISH ? 14 : 1;
        $hour = now('Asia/Taipei')->hour;

        return $claim->status === 'rejected' && $claim->attempts < self::MAX_ATTEMPTS
            && $claim->retry_at !== null && $claim->retry_at <= now()->timestamp
            && $claim->revision === $this->revision()
            && $hour > 9 && $hour < 21 && $this->card->created_at?->gte(now()->subDays($days)->startOfDay())
            && ! PlatformCards::where('platform_id', $this->platform->id)
                ->where('updated_at', '>=', now()->subMinutes(120))->exists();
    }

    /** Called only under the card and destination locks. A crash leaves a closed slot. */
    public function begin(): bool
    {
        if (! $this->available()) {
            return false;
        }
        $values = [
            'claimed_at' => now(), 'status' => 'unknown', 'http_status' => null,
            'retry_at' => null, 'revision' => $this->revision(),
        ];
        if ($this->claim()->where('status', 'rejected')->where('attempts', '<', self::MAX_ATTEMPTS)
            ->where('revision', $values['revision'])->where('retry_at', '<=', now()->timestamp)
            ->update($values + ['attempts' => DB::raw('attempts + 1')])) {
            return true;
        }

        return DB::table('social_delivery_claims')->insertOrIgnore(
            $this->key() + ['purpose' => 'post'] + $values
        ) === 1;
    }

    public function sent(): void
    {
        $this->claim()->update(['status' => 'sent']);
    }

    /** Persist only a classification and numeric metadata, never provider payloads or URLs. */
    public function failure(Response $response, bool $preparation, bool $conflicting, bool $canRestart = true): ?int
    {
        $code = $response->status();
        $rejected = $preparation || (! $conflicting && in_array($code, [400, 401, 403, 404, 413, 422, 429], true));
        $delay = null;
        if ($canRestart && $rejected && ! $conflicting && $code === 429 && $this->claim()->value('attempts') < self::MAX_ATTEMPTS) {
            $delay = $this->retryDelay($response);
        }

        $this->claim()->update([
            'status' => $rejected ? 'rejected' : 'unknown', 'http_status' => $code,
            'retry_at' => $delay === null ? null : now()->timestamp + $delay,
        ]);

        Log::warning('Platform delivery did not confirm success', $this->key() + [
            'status' => $rejected ? 'rejected' : 'unknown', 'http_status' => $code, 'delay' => $delay,
        ]);

        return $delay;
    }

    private function retryDelay(Response $response): ?int
    {
        $delays = [];
        foreach ([$response->header('Retry-After'), $response->json('retry_after'), $response->json('parameters.retry_after')] as $hint) {
            if ($hint === null || $hint === '') {
                continue;
            }
            if (is_numeric($hint) && $hint >= 0 && $hint <= 86400 * 14) {
                $delays[] = (int) ceil((float) $hint);
            } elseif (is_string($hint) && ($date = \DateTimeImmutable::createFromFormat(DATE_RFC7231, $hint))) {
                $delays[] = $date->getTimestamp() - now()->timestamp;
            } else {
                return null;
            }
        }

        // Queue timestamps are whole seconds. Avoid rounding down an absolute deadline.
        $delay = $delays ? max(1, max($delays)) : 60;

        return $delay <= 86400 * 14 ? $delay + (int) (now()->micro > 0) : null;
    }
}
