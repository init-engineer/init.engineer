<?php

namespace App\Console\Commands\Social;

use App\Domains\Social\Models\Platform;
use App\Domains\Social\Models\PlatformCards;
use App\Domains\Social\Services\CardDelivery;
use App\Domains\Social\Services\PlatformDispatch;

trait SchedulesPlatformCards
{
    private function schedulePlatforms(iterable $cards, string $action): bool
    {
        $platforms = Platform::where('action', $action)->active()->pluck('id')->all();
        $date = now()->subMinutes($this->delayMinutes);
        $skip = $this->delayMode ? PlatformCards::whereIn('platform_id', $platforms)
            ->where('created_at', '>=', $date)->distinct()->pluck('platform_id')->all() : [];
        $cooldown = count($skip);
        $locked = 0;
        $failed = false;
        $delivery = app(CardDelivery::class);

        foreach ($cards as $card) {
            foreach ($platforms as $id) {
                if (in_array($id, $skip, true)) {
                    continue;
                }
                if ($this->delayMode && PlatformCards::where('platform_id', $id)->where('updated_at', '>=', $date)->exists()) {
                    $skip[] = $id;
                    ++$cooldown;
                    continue;
                }
                $result = $delivery->scheduleResults($card->id, $action, $id)[$id] ?? null;
                if ($result === null) {
                    continue;
                }
                // Never substitute another card for a locked or failed attempt.
                if ($this->delayMode || $result !== PlatformDispatch::Accepted) {
                    $skip[] = $id;
                }
                if ($result === PlatformDispatch::Failed) {
                    $failed = true;
                } elseif ($result === PlatformDispatch::Locked) {
                    ++$locked;
                }
            }
        }

        if ($cooldown || $locked) {
            $this->line("暫緩平台數：間隔限制 {$cooldown}，已有任務鎖 {$locked}。");
        }
        if ($failed) {
            $this->error('平台入列或同步派送失敗，請查閱派送紀錄。');
        }

        return !$failed;
    }
}
