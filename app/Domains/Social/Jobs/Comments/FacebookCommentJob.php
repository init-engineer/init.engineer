<?php

namespace App\Domains\Social\Jobs\Comments;

use App\Domains\Social\Models\Platform;
use App\Domains\Social\Models\PlatformCards;
use App\Domains\Social\Services\CardDelivery;
use App\Domains\Social\Services\CommentsService;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Class FacebookCommentJob.
 */
class FacebookCommentJob implements ShouldQueue
{
    use Dispatchable,
        InteractsWithQueue,
        Queueable,
        SerializesModels;

    /**
     * @var Platform
     */
    protected $platform;

    /**
     * @var PlatformCards
     */
    protected $platformCards;

    /**
     * @var string
     */
    protected $graphVersion;

    /**
     * @var string
     */
    protected $userId;

    /**
     * @var string
     */
    protected $postId;

    /**
     * @var string
     */
    protected $accessToken;

    /**
     * @var string
     */
    protected $after = null;

    /**
     * Create a new job instance.
     *
     * @param Platform $platform
     * @param PlatformCards $platformCards
     * @param string $userId
     * @param string $postId
     * @param string $accessToken
     * @param string $after = null
     *
     * @return void
     */
    public function __construct(
        $platform,
        $platformCards,
        string $userId,
        string $postId,
        string $accessToken,
        ?string $after = null
    ) {
        $this->platform = $platform;
        $this->platformCards = $platformCards;
        $this->userId = $userId;
        $this->postId = $postId;
        $this->accessToken = $accessToken;
        $this->after = $after;
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        if (!app(CardDelivery::class)->mayFetch($this->platform, $this->platformCards, Platform::TYPE_FACEBOOK)) {
            return;
        }
        if ((string) ($this->platform->config['user_id'] ?? '') !== $this->userId
            || $this->platformCards->platform_string_id !== $this->postId) {
            return;
        }

        /**
         * 建構 CommentsService 物件
         */
        $container = Container::getInstance();
        $commentService = $container->make(CommentsService::class);

        /**
         * 整理 $url 呼叫的 API URL
         */
        $url = sprintf(
            'https://graph.facebook.com/%s_%s/comments?access_token=%s&limit=25&fields=%s',
            $this->userId,
            $this->postId,
            $this->accessToken,
            'created_time,message,id,from{id,name},comments{created_time,message,id,from{id,name}}',
        );

        if ($this->after !== null) {
            $url = sprintf(
                '%s&after=%s',
                $url,
                $this->after,
            );
        }

        /**
         * 獲得 Comments 資訊
         */
        $response = Http::get($url);
        $responseBody = $response->json();

        /**
         * 整理 Comments 並判斷是否繼續遞迴去獲取接續的 Comments
         */
        if (!$response->successful() || !is_array($responseBody['data'] ?? null)) {
            return;
        }

        // Serialize overlapping pages for this link, after the network request.
        $imported = DB::transaction(function () use ($responseBody, $commentService) {
            if (DB::getDriverName() === 'sqlite') {
                PlatformCards::whereKey($this->platformCards->id)->toBase()->update(['id' => DB::raw('id')]);
            }
            $link = PlatformCards::lockForUpdate()->find($this->platformCards->id);
            if (!$link || !app(CardDelivery::class)->mayFetch($this->platform, $this->platformCards, Platform::TYPE_FACEBOOK)) {
                return false;
            }
            $this->platformCards = $link;
            $skipped = 0;
            foreach ($responseBody['data'] as $comment) {
                $replies = $comment['comments']['data'] ?? [];
                if (!$this->import($commentService, $comment)) {
                    ++$skipped;
                    // An attachment-only update can still have replies to an existing root.
                    if (!isset($comment['id']) || !$replies || !$this->platformCards->card->comments()
                        ->where('platform_card_id', $this->platformCards->id)->where('comment_id', $comment['id'])
                        ->whereNull('reply')->exists()) {
                        $skipped += count($replies);
                        continue;
                    }
                }
                foreach ($replies as $reply) {
                    if (!$this->import($commentService, $reply, $comment['id'])) {
                        ++$skipped;
                    }
                }
            }
            if ($skipped) {
                activity('social comments - facebook')->performedOn($this->platformCards)
                    ->log("Skipped $skipped comments without usable text or parent");
            }

            return true;
        }, 3);

        $after = $responseBody['paging']['cursors']['after'] ?? null;
        if ($imported && isset($responseBody['paging']['next']) && is_string($after) && $after !== '' && $after !== $this->after) {
            dispatch(new self($this->platform, $this->platformCards, $this->userId, $this->postId, $this->accessToken, $after))
                ->onQueue('lowest');
        }
    }

    private function import(CommentsService $service, array $row, ?string $parent = null): bool
    {
        if (!isset($row['id']) || !is_string($row['message'] ?? null) || trim($row['message']) === '') {
            return false;
        }

        $existing = $this->platformCards->card->comments()->withTrashed()
            ->where('platform_card_id', $this->platformCards->id)->where('comment_id', $row['id'])->first();
        if ($existing) {
            if ($existing->trashed() || $existing->reply !== $parent) {
                return false;
            }
            if ($existing->content !== $row['message']) {
                $existing->content = $row['message'];
                $existing->save();
            }
        } else {
            $service->store([
                'card_id' => $this->platformCards->card_id,
                'platform_id' => $this->platform->id,
                'platform_card_id' => $this->platformCards->id,
                'comment_id' => $row['id'],
                'content' => $row['message'],
                'reply' => $parent,
                'created_at' => $row['created_time'] ?? now(),
            ]);
        }

        return true;
    }
}
