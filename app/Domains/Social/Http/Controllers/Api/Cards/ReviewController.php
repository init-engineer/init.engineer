<?php

namespace App\Domains\Social\Http\Controllers\Api\Cards;

use App\Domains\Social\Models\Cards;
use App\Domains\Social\Services\CardsService;
use App\Domains\Social\Services\ReviewService;
use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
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
        if ($request->user()->isAdmin() && (bool) $status) {
            $response = Pipeline::send($request)
                ->through(app(Router::class)->resolveMiddleware(['admin']))
                ->then(fn (Request $request) => $this->vote($request, $card, true, true));

            if ($request->expectsJson() && $response instanceof RedirectResponse) {
                return response()->json(['redirect' => $response->getTargetUrl()], 403);
            }

            return $response;
        }

        return $this->vote($request, $card, (bool) $status);
    }

    private function vote(Request $request, Cards $card, bool $inFavor, bool $approve = false): JsonResponse
    {
        return DB::transaction(function () use ($request, $card, $inFavor, $approve) {
            $current = $this->cardsService->lockForReview($card);
            abort_unless($current?->isPublish(), 404);
            $voter = $request->user()->fresh();
            abort_unless($voter?->isActive() && (!$approve || $voter->isAdmin()), 403);

            $previous = $this->reviewService->haveVoted($current, $voter);
            if (!$previous['voted']) {
                if ($approve) {
                    $latest = Cards::active()->latest('updated_at')->first();
                    $dispatch = !$latest?->updated_at || Carbon::now()->addMinutes(60)->gt($latest->updated_at);
                    $this->cardsService->approve($current, $dispatch);
                }
                $agent = $request->userAgent();
                $this->reviewService->store([
                    'model_id' => $voter->id,
                    'card_id' => $current->id,
                    'point' => $inFavor ? 1 : -1,
                    'ip_address' => $request->ip(),
                    // The reviews table uses the project's 191-character string columns.
                    'user_agent' => $agent === null ? null : mb_substr($agent, 0, 191),
                ]);
            }

            return response()->json([
                'voted' => true,
                'selector' => $previous['selector'] ?? $inFavor,
                'count' => [
                    'yes' => $this->reviewService->findYesByVoted($current),
                    'no' => $this->reviewService->findNoByVoted($current),
                ],
            ]);
        }, 3);
    }
}
