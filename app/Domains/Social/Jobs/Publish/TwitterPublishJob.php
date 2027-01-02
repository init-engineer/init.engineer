<?php

namespace App\Domains\Social\Jobs\Publish;

use App\Domains\Social\Jobs\Push\TwitterPushCommentJob;
use App\Domains\Social\Models\Platform;
use App\Domains\Social\Services\CardDelivery;
use App\Domains\Social\Services\Content\ContentFluent;
use App\Domains\Social\Services\PlatformCardService;
use GuzzleHttp\Subscriber\Oauth\Oauth1;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Class TwitterPublishJob.
 *
 * @implements ShouldQueue, ShouldBeUnique
 */
class TwitterPublishJob implements ShouldQueue, ShouldBeUnique
{
    use ChecksPublication,
        Dispatchable,
        InteractsWithQueue,
        Queueable,
        SerializesModels;

    /**
     * Execute the job.
     *
     * 發表到 Twitter
     * 字數限制 280 字元，因此需要留言補充連結宣傳。
     *
     * @return void
     */
    public function handle()
    {
        if (!$this->ready(start: true)) {
            return;
        }

        /**
         * 判斷 Blog Name、Consumer Key、Consumer Secret、Token、Token Secret 是否為空
         */
        if (
            !isset($this->platform->config['consumer_app_key']) ||
            !isset($this->platform->config['consumer_app_secret']) ||
            !isset($this->platform->config['access_token']) ||
            !isset($this->platform->config['access_token_secret'])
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
         * 透過 Guzzle 的 OAuth1 來建立請求
         */
        $middleware = new Oauth1([
            'consumer_key'    => $this->platform->config['consumer_app_key'],
            'consumer_secret' => $this->platform->config['consumer_app_secret'],
            'token'           => $this->platform->config['access_token'],
            'token_secret'    => $this->platform->config['access_token_secret'],
        ]);

        /**
         * 開始執行通知
         */
        $client = Http::withoutRedirecting()->withMiddleware($middleware)
            ->withOptions([
                'auth' => 'oauth',
            ]);

        /**
         * 先判斷媒體是圖片(jpg、jpeg、png)還是動畫(gif)
         */
        $tweetType = explode('.', $this->cards->getPicture());
        $tweetType = array_pop($tweetType);
        $tweetType = ($tweetType === 'gif') ? 'tweet_gif' : 'tweet_image';

        /**
         * 先將圖片透過 multipart/form-data 的方式上傳到 Twitter
         */
        $pictureArray = explode('/', $this->cards->getPicture(),);
        if (!$this->ready()) {
            return;
        }
        $pictureResponse = $client->asMultipart()->post('https://upload.twitter.com/1.1/media/upload.json?media_category=' . $tweetType, [
            [
                'name' => 'media',
                'contents' => Storage::disk('local')->get($this->cards->pictureStoragePath()),
                'filename' => array_pop($pictureArray),
            ],
        ]);

        /**
         * 紀錄 picture response 資訊
         */
        activity('social cards - twitter publish - picture')
            ->performedOn($this->cards)
            ->log('HTTP ' . $pictureResponse->status());
        if (!$this->accepted($pictureResponse, 'media_id_string', preparation: true)) {
            return;
        }

        /**
         * 整理文章通知的內容
         */
        $status = $contentFluent->reset()
            ->header($this->cards->id)
            ->hr()
            ->body(Str::limit($this->cards->content, 200, ' ...'))
            ->build();

        /**
         * 將圖片拼到推文當中發表出去
         */
        if (!$this->ready(claim: true)) {
            return;
        }
        $tweetResponse = $client->asForm()->post('https://api.twitter.com/1.1/statuses/update.json', [
            'status' => $status,
            'media_ids' => $pictureResponse['media_id_string'],
        ]);

        /**
         * 紀錄 picture response 資訊
         */
        activity('social cards - twitter publish - tweet')
            ->performedOn($this->cards)
            ->log('HTTP ' . $tweetResponse->status());

        if (!$this->accepted($tweetResponse, 'id_str')) {
            return;
        }

        /**
         * 建立 PlatformCards 紀錄
         */
        $platformCard = $platformCardService->store([
            'platform_type' => Platform::TYPE_TWITTER,
            'platform_id' => $this->platform->id,
            'platform_string_id' => $tweetResponse->json()['id_str'],
            'platform_url' => sprintf(
                'https://twitter.com/%s/status/%s',
                $this->platform->config['pages_name'],
                $tweetResponse->json()['id_str'],
            ),
            'card_id' => $this->cards->id,
        ]);

        $this->delivery()->sent();

        /**
         * 紀錄 PlatformCards
         */
        activity('social cards - twitter platform card')
            ->performedOn($platformCard)
            ->log('Recorded platform link');

        if ($this->platform->action !== Platform::ACTION_PUBLISH
            || !app(CardDelivery::class)->eligible($this->cards->id, Platform::ACTION_PUBLISH)) {
            return;
        }

        /**
         * 建立 Discord 宣傳內容
         */
        $status = $contentFluent->reset()
            ->footer(sprintf('💖 %s Discord', appName() . Str::random(8)))
            ->footer('👉 https://discord.gg/tPhnrs2')
            ->build();

        /**
         * 對社群文章執行 Discord 宣傳留言
         */
        dispatch(new TwitterPushCommentJob($this->platform, $platformCard, $status))->onQueue('medium');

        /**
         * 建立文章宣傳內容
         */
        $status = $contentFluent->reset()
            ->footer(sprintf('💖 %s 全平台', appName() . Str::random(8)))
            ->footer('👉 ' . route('frontend.social.cards.show', ['id' => $this->cards->id]))
            ->build();

        /**
         * 對社群文章執行文章宣傳留言
         */
        dispatch(new TwitterPushCommentJob($this->platform, $platformCard, $status))->onQueue('medium');

        return;
    }
}
