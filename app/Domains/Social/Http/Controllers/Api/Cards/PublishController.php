<?php

namespace App\Domains\Social\Http\Controllers\Api\Cards;

use App\Domains\Social\Events\Cards\ArticleCreated;
use App\Domains\Social\Events\Cards\PictureCreated;
use App\Domains\Social\Http\Requests\Api\Publish\PublishArticleRequest;
use App\Domains\Social\Http\Requests\Api\Publish\PublishPictureRequest;
use App\Domains\Social\Http\Requests\Api\Publish\PublishPlatformRequest;
use App\Domains\Social\Http\Resources\CardResource;
use App\Domains\Social\Models\Ads;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Services\AdsService;
use App\Domains\Social\Services\CardsService;
use App\Domains\Social\Services\Image\ImagesGenerator;
use App\Http\Controllers\Controller;
use App\Domains\Social\Services\Posting\Contribution;
use App\Domains\Social\Services\Posting\PostingAttempt;
use App\Domains\Social\Services\Posting\PostingEligibility;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PublishController extends Controller
{
    public function __construct(private CardsService $service, private Contribution $contribution)
    {
    }

    public function eligibility(Request $request)
    {
        return response()->json(['restriction' => PostingEligibility::restriction($request->user())])
            ->header('Cache-Control', 'private, no-store');
    }

    public function article(PublishArticleRequest $request)
    {
        return $this->submit($request, false);
    }

    public function picture(PublishPictureRequest $request)
    {
        return $this->submit($request, true);
    }

    private function submit(Request $request, bool $upload)
    {
        $data = $request->validated();
        $attempt = PostingAttempt::post($data['content'],
            $upload ? hash_file('sha256', $data['picture']->getRealPath()) : null,
            style: $upload ? null : $data['config']);
        $path = null;
        try {
            $result = $this->contribution->write($request, $attempt, function ($user) use ($data, $upload, &$path) {
                if ($upload) {
                    $path = $data['picture']->store('private/cards/custom', 'local');
                    abort_unless($path, 500);
                    $config = ['type' => 'picture'];
                } else {
                    $image = app(ImagesGenerator::class)->content($data['content'])
                        ->theme($data['config']['theme'])->font($data['config']['font'])->build();
                    $path = $image['picture'];
                    $config = ['type' => 'article', 'ads' => $image['ads']] + $data['config'];
                }
                $card = $this->service->store([
                    'model_id' => $user->id, 'content' => $data['content'], 'config' => $config,
                    'picture' => ['local' => $path], 'ip_address' => null, 'user_agent' => null,
                ]);
                if ($config['ads']['result'] ?? false) {
                    app(AdsService::class)->deploy(Ads::lockForUpdate()->findOrFail($config['ads']['data']['id']), $card);
                }

                return $card;
            });
        } catch (\Throwable $e) {
            if ($path && str_starts_with($path, 'private/cards/')) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }

        // Never serialize an unscoped model from the transaction, even on receipt replay.
        $card = Cards::publish()->where('model_id', $request->user()->id)->find($result->id);
        if (!$card || !$card->canBePublished()) {
            return $this->contribution->held();
        }
        if (!$result->replayed) {
            event($upload ? new PictureCreated($card) : new ArticleCreated($card));
        }

        return (new CardResource($card))->additional(['replayed' => $result->replayed])
            ->response()->setStatusCode($result->replayed ? 200 : 201);
    }

    /**
     * 指定文章發佈到社群平台
     *
     * @param PublishPlatformRequest $request
     * @param Cards $card
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function publish(PublishPlatformRequest $request, Cards $card)
    {
        // This legacy placeholder never dispatched a job. Only the authorized
        // backend platform route can request a manual delivery.
        abort(404);
    }
}
