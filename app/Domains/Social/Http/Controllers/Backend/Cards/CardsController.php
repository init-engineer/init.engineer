<?php

namespace App\Domains\Social\Http\Controllers\Backend\Cards;

use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Platform;
use App\Domains\Social\Services\CardDelivery;
use App\Domains\Social\Services\CardsService;
use App\Domains\Social\Services\Posting\Contribution;
use App\Domains\Social\Services\Posting\PostingAttempt;
use App\Domains\Auth\Models\User;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * Class CardsController.
 */
class CardsController extends Controller
{
    /**
     * @var CardsService
     */
    protected $cardsService;

    /**
     * CardsController constructor.
     *
     * @param CardsService $cardsService
     */
    public function __construct(CardsService $cardsService)
    {
        $this->cardsService = $cardsService;
    }

    /**
     * @return \Illuminate\View\View
     */
    public function index()
    {
        return view('backend.social.cards.index');
    }

    // The legacy admin form submitted banner attributes and had no StoreCardsRequest.
    // Use the same editor, validation, captcha and receipts as every other contributor.
    public function create()
    {
        return redirect()->route('frontend.social.cards.publish.article');
    }

    public function store(Request $request)
    {
        $message = '請由投稿頁面送出文章或圖片。';
        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 422);
        }

        return $this->create()->withFlashWarning($message);
    }

    /**
     * @param Cards $cards
     *
     * @return mixed
     */
    public function show(Cards $cards)
    {
        return view('backend.social.cards.show')
            ->with('deliveries', app(CardDelivery::class)->history($cards->id))
            ->with('cards', $cards);
    }

    /**
     * @param Cards $cards
     *
     * @return mixed
     */
    public function edit(Cards $cards)
    {
        return view('backend.social.cards.edit')
            ->with('cards', $cards);
    }

    /**
     * @param Cards $cards
     *
     * @return mixed
     * @throws \Throwable
     */
    public function platform(Cards $cards)
    {
        $this->cardsService->ensurePublishable($cards);
        abort_unless(Cards::active()->whereKey($cards->id)->exists(), 403);
        return $this->schedulePlatform($cards, Platform::ACTION_PUBLISH);
    }

    /**
     * @param Cards $cards
     *
     * @return mixed
     * @throws \Throwable
     */
    public function notification(Cards $cards)
    {
        $this->cardsService->ensurePublishable($cards);
        return $this->schedulePlatform($cards, Platform::ACTION_NOTIFICATION);
    }

    private function schedulePlatform(Cards $cards, string $action)
    {
        $accepted = app(CardDelivery::class)->schedule($cards->id, $action);
        $redirect = redirect()->route('admin.social.cards.show', $cards);
        if (!$accepted) {
            return $redirect->withFlashWarning('本次沒有新增排程或確認送達。請核對外送狀態、既有排程與平台設定。');
        }

        return $redirect->withFlashSuccess('至少一個平台已受理排程或確認送達，請查看各平台外送狀態。');
    }

    /**
     * @param Request $request
     * @param Cards $cards
     *
     * @return mixed
     * @throws \Throwable
     */
    public function update(Request $request, Cards $cards, Contribution $writer)
    {
        // These routes manage the original submission, never a platform-specific post.
        $data = $request->validate([
            'content' => ['required', 'string', 'max:4096'],
            'platform_id' => ['missing'],
        ]);
        abort_unless($cards->model_type === User::class, 403);
        $author = $writer->contributor($cards->model_id);
        $attempt = PostingAttempt::post($data['content'], editId: $cards->id);
        $writer->write($request, $attempt, function ($user) use ($data, $cards) {
            $current = Cards::lockForUpdate()->findOrFail($cards->id);
            abort_unless($current->model_type === User::class && $current->model_id === $user->id, 409);

            return $this->cardsService->update($current, $data);
        }, $author);
        if (!Cards::whereKey($cards->id)->exists()) {
            return $request->expectsJson() ? $writer->held()
                : redirect()->route('admin.social.cards.index')->withFlashWarning('已送交人工複核，通過前不會公開。');
        }

        if ($cards->isInactive() && $request->user()->can('admin.social.cards.reactivate')) {
            return redirect()->route('admin.social.cards.deactivated')->withFlashSuccess(__('The cards was successfully updated.'));
        }

        return redirect()->route('admin.social.cards.show', $cards)->withFlashSuccess(__('The cards was successfully updated.'));
    }

    /**
     * @param Request $request
     * @param Cards $cards
     *
     * @return mixed
     * @throws \App\Exceptions\GeneralException
     */
    public function destroy(Request $request, Cards $cards)
    {
        $request->validate(['platform_id' => ['missing']]);
        $this->cardsService->delete($cards);

        return redirect()->route('admin.social.cards.deleted')->withFlashSuccess(__('The cards was successfully deleted.'));
    }
}
