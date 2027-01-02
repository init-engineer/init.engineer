<?php

namespace App\Console\Commands\Social;

use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Platform;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Class PlatformCardsPublish.
 *
 * @extends Command
 */
class PlatformCardsPublish extends Command
{
    use SchedulesPlatformCards;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'social:platform-card-publish';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '檢查近期通過群眾審核的文章，是否有被發表到社群平台。';

    /**
     * 勿擾模式
     * 當天 {start}:00 ~ 隔日 {end}:00
     * start = doNotDisturbStart
     * end   = doNotDisturbEnd
     *
     * 深夜、凌晨盡量不進行社群平台發布
     *
     * @var bool
     */
    protected $doNotDisturbMode = true;

    /**
     * 勿擾模式 開始時間
     *
     * @var int
     */
    protected $doNotDisturbStart = 21;

    /**
     * 勿擾模式 結束時間
     *
     * @var int
     */
    protected $doNotDisturbEnd = 9;

    /**
     * 延遲模式
     * 社群文章如果在 $delayMinutes 分鐘內，已經有通過文章的話，
     * 那就先暫時休息避免短時間通過大量文章，造成洪流攻擊社群平台而遭處置。
     *
     * @var bool
     */
    protected $delayMode = true;

    /**
     * 延遲分鐘數
     *
     * @var int
     */
    protected $delayMinutes = 120;

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        /**
         * 紀錄執行時的時間戳記
         */
        $startCarbonTime = Carbon::now('Asia/Taipei');
        $startCarbonString = $startCarbonTime->format('H:i:s');

        echo "========================================\n\r";
        echo "[$startCarbonString] 檢查近期通過群眾審核的文章，是否有被發表到社群平台。\n\r";
        echo "========================================\n\r";

        /**
         * 當天 {start}:00 ~ 隔日 {end}:00
         * start = doNotDisturbStart
         * end   = doNotDisturbEnd
         *
         * 深夜、凌晨盡量不進行社群平台發布
         */
        if ($this->doNotDisturbMode) {
            $hour = Carbon::now('Asia/Taipei')->hour;
            if ($this->doNotDisturbStart >= $this->doNotDisturbEnd) {
                // 如果開始時間是 00:00 過後
                if ($hour >= $this->doNotDisturbStart ||
                     $hour <= $this->doNotDisturbEnd) {
                    $this->line('勿擾時段，暫緩平台派送。');

                    return Command::SUCCESS;
                }
            } else {
                // 如果開始時間是 23:59 以前
                if ($hour >= $this->doNotDisturbStart &&
                     $hour <= $this->doNotDisturbEnd) {
                    $this->line('勿擾時段，暫緩平台派送。');

                    return Command::SUCCESS;
                }
            }
        }

        /**
         * 抓出 14 天以內，群眾審核通過、尚未被刪除的文章
         */
        $cards = Cards::whereDate('created_at', '>=', Carbon::now()->subDays(14))
            ->active(true)
            ->blockade(false)
            ->get();

        if (!$this->schedulePlatforms($cards, Platform::ACTION_PUBLISH)) {
            return Command::FAILURE;
        }

        /**
         * 紀錄結束時的時間戳記
         */
        $endCarbonTime = Carbon::now('Asia/Taipei');
        $endCarbonString = $endCarbonTime->format('H:i:s');

        /**
         * 計算整個 Command 執行時間
         */
        $diffCarbonTimeSeconds = $startCarbonTime->diffInSeconds($endCarbonTime);
        $diffHours = (int) ($diffCarbonTimeSeconds / 3600);
        $diffMinutes = (int) (($diffCarbonTimeSeconds - ($diffHours * 3600)) / 60);
        $diffSeconds = $diffCarbonTimeSeconds - ($diffHours * 3600) - ($diffMinutes * 60);

        /**
         * 輸出報表
         */
        echo "========================================\n\r";
        echo "[$endCarbonString] 完成檢查近期通過群眾審核的文章，是否有被發表到社群平台。\n\r";
        echo sprintf(
            "總共耗時 %s:%s:%s\n\r",
            str_pad($diffHours, 2, '0', STR_PAD_LEFT),
            str_pad($diffMinutes, 2, '0', STR_PAD_LEFT),
            str_pad($diffSeconds, 2, '0', STR_PAD_LEFT),
        );
        echo "========================================\n\r";

        return Command::SUCCESS;
    }
}
