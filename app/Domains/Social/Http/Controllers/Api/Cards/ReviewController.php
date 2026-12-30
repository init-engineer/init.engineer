<?php

namespace App\Domains\Social\Http\Controllers\Api\Cards;

use App\Domains\Social\Jobs\Publish\BskyPublishJob;
use App\Domains\Social\Jobs\Publish\DiscordPublishJob;
use App\Domains\Social\Jobs\Publish\FacebookPublishJob;
use App\Domains\Social\Jobs\Publish\PlurkPublishJob;
use App\Domains\Social\Jobs\Publish\TelegramPublishJob;
use App\Domains\Social\Jobs\Publish\TumblrPublishJob;
use App\Domains\Social\Jobs\Publish\TwitterPublishJob;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Platform;
use App\Domains\Social\Services\CardsService;
use App\Domains\Social\Services\ReviewService;
use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Pipeline;
use Symfony\Component\HttpFoundation\Response;

/**
 * Class ReviewController.
 */
class ReviewController extends Controller
{
    /**
     * @var CardsService
     */
    protected $cardsService;

    /**
     * @var ReviewService
     */
    protected $reviewService;

    /**
     * ReviewController constructor.
     *
     * @param CardsService $cardsService
     * @param ReviewService $reviewService
     */
    public function __construct(CardsService $cardsService, ReviewService $reviewService)
    {
        $this->cardsService = $cardsService;
        $this->reviewService = $reviewService;
    }

    /**
     * @param Request $request
     * @param Cards $card
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function haveVoted(Request $request, Cards $card)
    {
        $voted = $this->reviewService->haveVoted($card, $request->user());
        if ($voted['voted'] || $request->user()->isAdmin()) {
            $voted['count'] = [
                'yes' => $this->reviewService->findYesByVoted($card),
                'no' => $this->reviewService->findNoByVoted($card),
            ];
        }

        return response()->json($voted, 200);
    }

    /**
     * @param Request $request
     * @param Cards $card
     * @param $status
     *
     * @return Response
     */
    public function voting(Request $request, Cards $card, $status): Response
    {
        $voted = $this->reviewService->haveVoted($card, $request->user());
        if ($voted['voted']) {
            return response()->json([
                'voted' => true,
                'count' => [
                    'yes' => $this->reviewService->findYesByVoted($card),
                    'no' => $this->reviewService->findNoByVoted($card),
                ],
            ], 200);
        }

        // 管理員的贊成票會直接核准及發布，先套用和管理 API 相同的驗證。
        if ($request->user()->isAdmin() && (bool) $status) {
            $response = Pipeline::send($request)
                ->through(app(Router::class)->resolveMiddleware(['admin']))
                ->then(fn (Request $request) => $this->approve($request, $card));

            if ($request->expectsJson() && $response instanceof RedirectResponse) {
                return response()->json(['redirect' => $response->getTargetUrl()], 403);
            }

            return $response;
        }

        return $this->recordVote($request, $card, (bool) $status);
    }

    private function approve(Request $request, Cards $card): JsonResponse
    {
        /**
         * 將文章切換為已認證狀態
         */
        $model = $this->cardsService->mark($card, true);

        /**
         * 通知投稿者文章通過審核
         */
        $model->sendPublishNotification();

        /**
         * 如果上一篇通過審核的文章距今已超過 60 分鐘，那就順便發表到社群平台上。
         */
        $latestCard = Cards::where('active', 1)->orderBy('updated_at', 'DESC')->first();
        $now = Carbon::now()->addMinutes(60);

        if ($latestCard && $now->timestamp > $latestCard->updated_at->timestamp) {
            /**
             * 先把需要發表的社群平台抓出來
             */
            $platforms = Platform::where('action', Platform::ACTION_PUBLISH)
                ->active()
                ->get();

            /**
             * 根據社群平台逐一發佈
             */
            foreach ($platforms as $platform) {
                switch ($platform->type) {
                    /**
                     * 丟給負責發表文章到 Facebook 的 Job
                     */
                    case Platform::TYPE_FACEBOOK:
                        dispatch(new FacebookPublishJob($model, $platform))->onQueue('highest');
                        break;

                    /**
                     * 丟給負責發表文章到 Twitter 的 Job
                     */
                    case Platform::TYPE_TWITTER:
                        dispatch(new TwitterPublishJob($model, $platform))->onQueue('highest');
                        break;

                    /**
                     * 丟給負責發表文章到 Plurk 的 Job
                     */
                    case Platform::TYPE_PLURK:
                        dispatch(new PlurkPublishJob($model, $platform))->onQueue('highest');
                        break;

                    /**
                     * 丟給負責發表文章到 Discord 的 Job
                     */
                    case Platform::TYPE_DISCORD:
                        dispatch(new DiscordPublishJob($model, $platform))->onQueue('highest');
                        break;

                    /**
                     * 丟給負責發表文章到 Tumblr 的 Job
                     */
                    case Platform::TYPE_TUMBLR:
                        dispatch(new TumblrPublishJob($model, $platform))->onQueue('highest');
                        break;

                    /**
                     * 丟給負責發表文章到 Telegram 的 Job
                     */
                    case Platform::TYPE_TELEGRAM:
                        dispatch(new TelegramPublishJob($model, $platform))->onQueue('highest');
                        break;

                    /**
                     * 丟給負責發表文章到 Bsky 的 Job
                     */
                    case Platform::TYPE_BSKY:
                        dispatch(new BskyPublishJob($model, $platform))->onQueue('highest');
                        break;

                    /**
                     * 其它並不在支援名單當中的社群
                     */
                    default:
                        /**
                         * 直接把資料寫入 Activity log 以便日後查核
                         */
                        activity('social cards - undefined publish')
                            ->performedOn($card)
                            ->log(json_encode($model));
                        break;
                }
            }
        }

        return $this->recordVote($request, $card, true);
    }

    private function recordVote(Request $request, Cards $card, bool $inFavor): JsonResponse
    {
        $this->reviewService->store([
            'model_id' => $request->user()->id,
            'card_id' => $card->id,
            'point' => $inFavor ? 1 : -1,
            'ip_address' => $request->ip(),
            'user_agent' => $request->header('User-Agent'),
        ]);

        return response()->json([
            'voted' => true,
            'count' => [
                'yes' => $this->reviewService->findYesByVoted($card),
                'no' => $this->reviewService->findNoByVoted($card),
            ],
        ], 200);
    }
}
