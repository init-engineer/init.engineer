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
        $reply = $data['reply'] ?? null;
        $attempt = PostingAttempt::comment($data['comments'], $card->id, $reply);
        $result = $writer->write($request, $attempt, function ($user) use ($card, $reply, $data) {
            $current = Cards::publish()->lockForUpdate()->find($card->id);
            abort_unless($current, 404);
            if ($reply !== null) {
                $parent = $current->comments()->visible()->whereNull('reply')
                    ->where('comment_id', $reply)->lockForUpdate()->first();
                abort_unless($parent && $parent->comment_id === $reply, 404);
            }

            return $this->service->store($data + [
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
