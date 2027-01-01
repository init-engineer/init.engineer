<?php

namespace App\Domains\Social\Jobs\Push;

use App\Domains\Social\Models\Platform;
use App\Domains\Social\Models\PlatformCards;
use App\Domains\Social\Services\CardDelivery;

trait ChecksPromotion
{
    public bool $deleteWhenMissingModels = true;
    private ?int $cardId = null;
    private ?string $remoteId = null;

    private function rememberDestination(Platform $platform, PlatformCards $link): void
    {
        $this->platform = $platform->withoutRelations();
        $this->platformCard = $link->withoutRelations();
        $this->cardId = $link->card_id;
        $this->remoteId = $link->platform_string_id;
    }

    private function claimComment(string $type, string $message): bool
    {
        $delivery = app(CardDelivery::class);
        $platform = Platform::active()->where('type', $type)
            ->where('action', Platform::ACTION_PUBLISH)->find($this->platform->id);
        if (!$platform || !$this->remoteId || !$this->cardId) {
            return false;
        }

        $link = PlatformCards::where('active', true)->where('platform_id', $platform->id)
            ->where('platform_type', $type)->where('card_id', $this->cardId)->find($this->platformCard->id);
        $card = $delivery->eligible($this->cardId, Platform::ACTION_PUBLISH);
        if (!$link || $link->platform_string_id !== $this->remoteId || !$card) {
            return false;
        }
        $this->platform = $platform;
        $this->platformCard = $link;

        // Each platform can intentionally schedule more than one distinct footer.
        $digest = hash_hmac('sha256', $message, config('app.key'));

        return $delivery->claim($card, $platform, 'comment:' . $digest, $link);
    }
}
