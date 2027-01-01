<?php

namespace App\Domains\Social\Jobs\Publish;

use App\Domains\Social\Models\Platform;
use App\Domains\Social\Services\Content\ContentFluent;
use App\Domains\Social\Services\PlatformCardService;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Class TelegramPublishJob.
 */
class TelegramPublishJob implements ShouldQueue, ShouldBeUnique
{
    use ChecksPublication,
        Dispatchable,
        InteractsWithQueue,
        Queueable,
        SerializesModels;

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        if (!$this->ready(start: true)) {
            return;
        }

        /**
         * 判斷 Access token 與 Chat ID 是否為空
         */
        if (
            !isset($this->platform->config['chat_id']) ||
            !isset($this->platform->config['access_token'])
        ) {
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
        $contentFluent = $container->make(ContentFluent::class);
        $platformCardService = $container->make(PlatformCardService::class);

        /**
         * 整理文章通知的內容
         */
        $caption = $contentFluent->reset()
            ->header($this->cards->id)
            ->hr()
            ->body($this->cards->content)
            ->hr()
            ->footer(sprintf('💖 %s 官方 Discord 歡迎在這找到你的同溫層！', appName()))
            ->footer('👉 https://discord.gg/tPhnrs2')
            ->hr()
            ->footer('💖 全平台留言、文章詳細內容')
            ->footer('👉 ' . route('frontend.social.cards.show', ['id' => $this->cards->id]))
            ->build();

        /**
         * Telegram caption 長度限制為 1024 字元
         * 如果超過限制，截斷內容並加上省略提示
         */
        if (mb_strlen($caption) > 1024) {
            $footerText = "\n\n...(內容過長，請點擊連結查看完整內容)\n💖 全平台留言、文章詳細內容\n👉 " . route('frontend.social.cards.show', ['id' => $this->cards->id]);
            $maxLength = 1024 - mb_strlen($footerText);
            $caption = mb_substr($caption, 0, $maxLength) . $footerText;
        }

        /**
         * 開始執行通知
         */
        $token = $this->platform->config['access_token'];
        $url = "https://api.telegram.org/bot$token/sendPhoto";

        // 取得檔案副檔名
        $extension = pathinfo($this->cards->getPicture(), PATHINFO_EXTENSION);

        // 根據副檔名設定 Content-Type
        $contentType = match(strtolower($extension)) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            default => 'application/octet-stream'
        };

        $path = $this->cards->pictureStoragePath();
        if (!$this->ready(claim: true)) {
            return;
        }
        $response = Http::attach(
            'photo',
            Storage::disk('local')->get($path),
            basename($path),
            ['Content-Type' => $contentType]
        )->post($url, [
            'chat_id' => $this->platform->config['chat_id'],
            'caption' => $caption,
        ]);

        /**
         * 紀錄 response 資訊
         */
        activity('social cards - telegram publish')
            ->performedOn($this->cards)
            ->log('HTTP ' . $response->status());

        /**
         * 檢查 API 回應是否成功
         */
        $responseData = $response->json();
        if (!$response->successful() || !isset($responseData['result']['message_id'])) {
            activity('social cards - telegram publish error')
                ->performedOn($this->cards)
                ->log('Telegram API response failed or missing message_id');

            return;
        }

        /**
         * 建立 PlatformCards 紀錄
         */
        $platformCard = $platformCardService->store([
            'platform_type' => Platform::TYPE_TELEGRAM,
            'platform_id' => $this->platform->id,
            'platform_string_id' => $responseData['result']['message_id'],
            'platform_url' => sprintf(
                'https://t.me/%s/%s',
                $this->platform->config['pages_name'],
                $responseData['result']['message_id'],
            ),
            'card_id' => $this->cards->id,
        ]);

        /**
         * 紀錄 PlatformCards
         */
        activity('social cards - telegram platform card')
            ->performedOn($platformCard)
            ->log('Recorded platform link');

        return;
    }
}
