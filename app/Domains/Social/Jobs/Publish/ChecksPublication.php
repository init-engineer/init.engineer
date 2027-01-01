<?php

namespace App\Domains\Social\Jobs\Publish;

use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Platform;
use App\Domains\Social\Services\CardDelivery;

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
        if (!$card || (int) $card->model_id !== $this->author || $delivery->alreadySent($card->id, $platform->id)) {
            return false;
        }

        // Never combine text, media or credentials from different revisions
        // if moderation or an edit intervened during an earlier HTTP call.
        if (!$start && ($card->content !== $this->cards->content || $card->picture !== $this->cards->picture
            || $platform->config !== $this->platform->config)) {
            return false;
        }
        $this->cards = $card;
        $this->platform = $platform;

        return !$claim || $delivery->claim($card, $platform, 'post');
    }
}
