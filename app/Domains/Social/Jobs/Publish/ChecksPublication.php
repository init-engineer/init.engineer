<?php

namespace App\Domains\Social\Jobs\Publish;

use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Platform;
use App\Domains\Social\Services\CardDelivery;
use App\Domains\Social\Services\PostDelivery;
use Illuminate\Http\Client\Response;

trait ChecksPublication
{
    public bool $deleteWhenMissingModels = true;
    public int $uniqueFor = 600;
    protected Cards $cards;
    protected Platform $platform;

    // Old payloads without a known purpose must not become a different kind
    // of delivery when someone changes platform settings while they wait.
    private ?string $purpose = null;
    private ?int $author = null;

    public function __construct(Cards $cards, Platform $platform)
    {
        $this->cards = $cards->withoutRelations();
        $this->platform = $platform->withoutRelations();
        $this->purpose = $platform->action;
        $this->author = $cards->model_id;
    }

    public function uniqueId(): string
    {
        return $this->cards->id . ':' . $this->platform->id . ':' . $this->purpose;
    }

    /** Rehydrate through scoped queries even when SerializesModels already ran. */
    private function ready(bool $start = false, bool $claim = false): bool
    {
        $delivery = app(CardDelivery::class);
        $platform = Platform::active()->find($this->platform->id);
        if (!$platform || $platform->action !== $this->purpose || !$delivery->matchesJob(self::class, $platform)) {
            return false;
        }
        $card = $delivery->eligible($this->cards->id, $this->purpose);
        if (!$card || (int) $card->model_id !== $this->author || !(new PostDelivery($card, $platform))->available()) {
            return false;
        }

        // Never combine text, media or credentials from different revisions
        // if moderation or an edit intervened during an earlier HTTP call.
        if (!$start && (!$card->hasSamePublicationAs($this->cards)
            || $platform->deliveryConfig() !== $this->platform->deliveryConfig())) {
            return false;
        }
        $this->cards = $card;
        $this->platform = $platform;

        return !$claim || $delivery->claim($card, $platform, 'post');
    }

    /** Transport exceptions can contain webhook URLs. Never copy them to worker logs. */
    public function middleware(): array
    {
        return [function ($job, $next) {
            try {
                return $next($job);
            } catch (\Throwable) {
                throw new \RuntimeException("Platform delivery failed for card {$this->cards->id}, platform {$this->platform->id}");
            }
        }];
    }

    private function delivery(): PostDelivery
    {
        return new PostDelivery($this->cards, $this->platform);
    }

    private function accepted(Response $response, string $key, bool $preparation = false): bool
    {
        $value = $response->json($key);
        $valid = (is_string($value) && trim($value) !== '') || (is_int($value) && $value > 0);
        if ($response->successful() && $valid && $response->json('ok', true) === true && !$response->json('error_code')
            && !$response->json('error') && !$response->json('errors')
            && ($key !== 'post_id' || preg_match('/^[^_]+_[^_]+$/D', (string) $value))
            && ($key !== 'plurk_id' || ctype_digit((string) $value))) {
            return true;
        }

        if (!$preparation || $this->ready(claim: true)) {
            $delay = $this->delivery()->failure($response, $preparation, $value !== null || $response->json('ok') === true
                || ($response->json('error_code') !== null && (int) $response->json('error_code') !== $response->status()));
            if ($this->job && !($this->job instanceof \Illuminate\Queue\Jobs\SyncJob)) {
                if ($delay !== null) {
                    $this->release($delay);
                } else {
                    $this->fail(new \RuntimeException('Unconfirmed platform delivery, HTTP '.$response->status()));
                }
            }
        }

        return false;
    }
}
