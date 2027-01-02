<?php

namespace App\Domains\Social\Http\Controllers\Api\Cards;

use App\Domains\Social\Http\Requests\Api\Comments\StoreCommentsRequest;
use App\Domains\Social\Http\Resources\CommentCollection;
use App\Domains\Social\Http\Resources\CommentResource;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Comments;
use App\Domains\Social\Services\Posting\Contribution;
use App\Domains\Social\Services\Posting\PostingAttempt;
use App\Domains\Social\Services\Moderation\ModerationGate;
use App\Domains\Social\Services\CommentsService;
use App\Http\Controllers\Controller;
use Illuminate\Support\Str;

/**
 * Class CommentsController.
 */
class CommentsController extends Controller
{
    /**
     * @var CommentsService
     */
    protected $service;

    /**
     * CommentsController constructor.
     *
     * @param CommentsService $service
     */
    public function __construct(CommentsService $service)
    {
        $this->service = $service;
    }

    /**
     * @param Cards $card
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function index(Cards $card)
    {
        return new CommentCollection($card->comments()
            ->visible()
            ->whereNull('reply')
            // Count matching roots before pagination, including those on other pages.
            ->select('social_comments.*')
            ->selectRaw('COUNT(*) OVER (PARTITION BY comment_id) AS matching_roots')
            ->with(['replys' => fn ($query) => $query->visible()->where('card_id', $card->getKey())])
            ->latest('id')
            ->paginate());
    }

    /**
     * @param StoreCommentsRequest $request
     * @param Cards $card
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(StoreCommentsRequest $request, Cards $card, Contribution $writer, ModerationGate $gate)
    {
        $data = $request->validated();
        // Both clients must fingerprint the same thread for retries and posting limits.
        $parentId = isset($data['parent_id']) ? (int) $data['parent_id'] : null;
        $reply = $data['reply'] ?? null;
        if ($parentId !== null) {
            $reply = $card->comments()->visible()->whereNull('reply')->whereKey($parentId)->value('comment_id');
            abort_unless(filled($reply), 404);
        }

        $attempt = PostingAttempt::comment($data['comments'], $card->id, $reply);
        $result = $writer->write($request, $attempt, function ($user) use ($card, $parentId, $reply, $data) {
            $current = Cards::publish()->lockForUpdate()->find($card->id);
            abort_unless($current, 404);
            if ($reply !== null) {
                // The stored relation uses only the platform key. Reject an ambiguous thread.
                $parents = $current->comments()->visible()->whereNull('reply')
                    ->where('comment_id', $reply)->lockForUpdate()->limit(2)->get(['id', 'comment_id']);
                abort_unless($parents->count() === 1 && $parents->first()->comment_id === $reply
                    && ($parentId === null || $parents->first()->id === $parentId), 404);
            }

            return $this->service->store([
                'comments' => $data['comments'], 'reply' => $reply,
                'card_id' => $current->id, 'platform_id' => 1, 'comment_id' => Str::random(32),
                'user_id' => $user->id, 'user_name' => $user->name, 'user_avatar' => $user->avatar,
            ]);
        });

        $comment = Comments::visible()->where('card_id', $card->id)->where('platform_id', 1)
            ->where('user_id', (string) $request->user()->id)->find($result->id);
        if (!$comment || !$gate->allows($comment)) {
            return $writer->held();
        }
        $writer->contributor($request->user()->id);

        return (new CommentResource($comment))->additional(['replayed' => $result->replayed])
            ->response()->setStatusCode($result->replayed ? 200 : 201);
    }
}
