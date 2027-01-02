<?php

namespace App\Console\Commands\Social;

use App\Domains\Social\Jobs\Comments\FacebookCommentsJob;
use App\Domains\Social\Jobs\Comments\PlurkCommentsJob;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Platform;
use App\Domains\Social\Services\CardDelivery;
use App\Domains\Social\Services\CommentsService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Class PlatformCommentsUpdate.
 *
 * @extends Command
 */
class PlatformCommentsUpdate extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'social:platform-comments-update';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '檢查所有社群平台的留言資訊。';

    /**
     * 每次更新的文章數量。
     *
     * @var int
     */
    protected $rowSize = 1;

    /**
     * @var Platform
     */
    protected $platform;

    /**
     * @var CommentsService
     */
    protected $commentsService;

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct(CommentsService $commentsService)
    {
        parent::__construct();

        $this->commentsService = $commentsService;
    }

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        /**
         * 抓出該次需要更新 Comments 的列表
         */
        $indexCache = Cache::get($this->signature . ':index', 1);
        $indexList = Cards::where('id', '>=', $indexCache)->orderBy('id')->limit($this->rowSize)->pluck('id')->all();
        if (!$indexList) {
            $indexList = Cards::orderBy('id')->limit($this->rowSize)->pluck('id')->all();
        }
        foreach ($indexList as $index) {
            $cards = app(CardDelivery::class)->eligible($index, Platform::ACTION_PUBLISH);
            if (!$cards) {
                continue;
            }
            foreach ($cards->platformCards()->where('active', true)->get() as $platformCard) {
                $platform = $platformCard->platform;
                if (!$platform?->active || $platform->type !== $platformCard->platform_type
                    || $platform->action !== Platform::ACTION_PUBLISH) {
                    continue;
                }
                $job = match ($platformCard->platform_type) {
                    Platform::TYPE_FACEBOOK => FacebookCommentsJob::class,
                    Platform::TYPE_PLURK => PlurkCommentsJob::class,
                    default => null,
                };
                if ($job && is_array($platform->config)) {
                    dispatch(new $job($platform, $platformCard))->onQueue('lowest');
                }
            }
        }

        $next = $indexList ? Cards::where('id', '>', end($indexList))->min('id') : null;
        Cache::put($this->signature . ':index', $next ?? Cards::min('id') ?? 1);

        return Command::SUCCESS;
    }
}
