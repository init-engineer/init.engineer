<?php

namespace App\Domains\Social\Jobs\Publish;

use App\Domains\Social\Models\Platform;
use App\Domains\Social\Services\PlatformCardService;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Class DiscordPublishJob.
 *
 * @implements ShouldQueue, ShouldBeUnique
 */
class DiscordPublishJob implements ShouldQueue, ShouldBeUnique
{
    use ChecksPublication,
        Dispatchable,
        InteractsWithQueue,
        Queueable,
        SerializesModels;

    /**
     * Execute the job.
     *
     * 發表到 Discord
     * 字數限制 2,000，所以不需要留言補充連結宣傳，只需要對內文下 Limit 即可。
     *
     * @return void
     */
    public function handle()
    {
        if (!$this->ready(start: true)) {
            return;
        }

        /**
         * 判斷 Webhook URL 是否為空
         */
        if (!isset($this->platform->config['webhook'])) {
            /**
             * Config 有問題，無法處理
             */
            activity('social cards - publish error')
                ->performedOn($this->cards)
                ->log('Missing platform configuration');

            return;
        }

        /**
         * 建立 Content 內容編排器
         */
        $container = Container::getInstance();
        $platformCardService = $container->make(PlatformCardService::class);

        /**
         * 開始執行通知
         */
        $url = $this->platform->config['webhook'];
        if (!$this->ready(claim: true)) {
            return;
        }
        $response = Http::withoutRedirecting()->post($url . '?wait=1', [
            'embeds' => [
                [
                    'title' => '#' . appName() . base_convert($this->cards->id, 10, 36),
                    'url' => route('frontend.social.cards.show', $this->cards->id),
                    'description' => Str::limit($this->cards->content, 1800, ' ...'),
                    'color' => 15258703,
                    'image' => [
                        'url' => $this->cards->getPicture(),
                    ],
                    'timestamp' => $this->cards->created_at,
                ],
            ],
        ]);

        /**
         * 紀錄 response 資訊
         */
        activity('social cards - discord publish')
            ->performedOn($this->cards)
            ->log('HTTP ' . $response->status());

        if (!$this->accepted($response, 'id')) {
            return;
        }

        /**
         * 建立 PlatformCards 紀錄
         */
        $platformCard = $platformCardService->store([
            'platform_type' => Platform::TYPE_DISCORD,
            'platform_id' => $this->platform->id,
            'platform_string_id' => $response->json()['id'],
            'platform_url' => sprintf(
                'https://discord.com/channels/%s/%s/%s',
                $this->platform->config['discord_id'],
                $this->platform->config['channel_id'],
                $response->json()['id'],
            ),
            'card_id' => $this->cards->id,
        ]);

        $this->delivery()->sent();

        /**
         * 紀錄 PlatformCards
         */
        activity('social cards - discord platform card')
            ->performedOn($platformCard)
            ->log('Recorded platform link');

        return;
    }
}
