<?php

namespace App\Console\Commands\Social;

use App\Domains\Social\Models\Cards;
use App\Domains\Social\Services\CardsService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Class ReviewsPublish.
 *
 * @extends Command
 */
class ReviewsPublish extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'social:reviews-publish';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '檢查群眾審核，並且將通過門檻的文章發表到社群平台。';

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
     * @var CardsService
     */
    protected $service;

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct(CardsService $service)
    {
        parent::__construct();

        $this->service = $service;
    }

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
        $startCarbonString = $startCarbonTime->format('H:m:s');

        echo "========================================\n\r";
        echo "[$startCarbonString] 開始進行檢查群眾審核，並且將通過門檻的文章發表到社群平台。\n\r";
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
            if (($this->doNotDisturbStart >= $this->doNotDisturbEnd &&
                // 如果開始時間是 00:00 過後
                ($hour >= $this->doNotDisturbStart || $hour <= $this->doNotDisturbEnd)) ||
                // 如果開始時間是 23:59 以前
                ($hour >= $this->doNotDisturbStart && $hour <= $this->doNotDisturbEnd)) {
                $this->line('勿擾時段，暫緩群眾審核。');
                return Command::SUCCESS;
            }
        }

        /**
         * 如果過去 $this->delayMinutes 分鐘內，有文章被審核通過的話，那就不進行審核文章的動作。
         */
        if ($this->delayMode) {
            $card = Cards::where('active', 1)->orderBy('updated_at', 'DESC')->first();
            $now = Carbon::now()->subMinutes($this->delayMinutes);

            if (isset($card) && $now->timestamp <= $card->updated_at->timestamp) {
                $this->line('尚未超過發布間隔，暫緩群眾審核。');
                return Command::SUCCESS;
            }
        }

        /**
         * 抓出 14 天以內，尚未發表、尚未被刪除的文章
         */
        $cards = Cards::whereDate('created_at', '>=', Carbon::now()->subDays(14))
            ->active(false)
            ->blockade(false)
            ->get();

        foreach ($cards as $candidate) {
            $approved = DB::transaction(function () use ($candidate) {
                $card = $this->service->lockForReview($candidate);
                if (!$card || $card->isActive() || !$card->canBePublished()) {
                    return false;
                }

                // Keep the original count and approval thresholds. Count votes only after
                // taking the same lock as the voting and moderation endpoints.
                $yes = $card->reviews()->where('point', '>=', 1)->count();
                $count = $yes + $card->reviews()->where('point', '<=', -1)->count();
                foreach ([10 => 100, 20 => 95, 30 => 90, 40 => 85, 50 => 80] as $minimum => $percent) {
                    if ($count >= $minimum && $yes * 100 >= $count * $percent) {
                        $this->service->approve($card);

                        return true;
                    }
                }

                return false;
            }, 3);
            if ($approved) {
                return Command::SUCCESS;
            }
        }

        /**
         * 紀錄結束時的時間戳記
         */
        $endCarbonTime = Carbon::now('Asia/Taipei');
        $endCarbonString = $startCarbonTime->format('H:m:s');

        /**
         * 計算整個 Command 執行時間
         */
        $diffCarbonTimeSeconds = $startCarbonTime->diffInSeconds($endCarbonTime);
        $diffHours = floor($diffCarbonTimeSeconds / 3600);
        $diffMinutes = floor(($diffCarbonTimeSeconds - ($diffHours * 3600)) / 60);
        $diffSeconds = $diffCarbonTimeSeconds % 60;

        /**
         * 輸出報表
         */
        echo "========================================\n\r";
        echo "[$endCarbonString] 完成群眾審核，並且將通過門檻的文章發表到社群平台。\n\r";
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
