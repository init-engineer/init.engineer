<?php

namespace App\Domains\Social\Services\Posting;

use App\Domains\Auth\Models\User;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Comments;
use App\Domains\Social\Services\Moderation\ModerationGate;
use App\Domains\Social\Services\Moderation\SourceRules;
use App\Services\RiskChallenge;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** One entry point for local contributions. Platform imports are not user submissions. */
final class Contribution
{
    public function __construct(
        private PostingGuard $guard,
        private ModerationGate $gate,
        private SourceRules $sources,
        private RiskChallenge $challenge,
    ) {
    }

    /** @param Closure(User): (Cards|Comments) $save */
    public function write(Request $request, PostingAttempt $attempt, Closure $save, ?User $author = null): PostingResult
    {
        $actor = $author ?? $request->user();
        $result = $this->guard->run($actor, $attempt, function (PostingDecision $decision) use ($actor, $attempt, $request, $save) {
            $user = $this->contributor($actor->id);
            if ($attempt->subjectId !== null) {
                // A moderator editing somebody else's post needs their own permission too.
                $this->contributor($request->user()->id);
            } else {
                PostingEligibility::ensure($user);
            }
            $assessment = $this->sources->inspect($attempt->text, $decision->reviewReasons);
            $reasons = $assessment['reasons'];

            if ($attempt->kind === 'post' && $attempt->subjectId === null) {
                // Keep the first-post challenge reachable during the first eligible day.
                $new = PostingEligibility::availableAt($user)?->gt(now()->subSeconds(config('posting_guard.new_account_seconds'))) ?? false;
                $first = !Cards::withoutGlobalScope('moderation')->withTrashed()
                    ->where('model_type', User::class)->where('model_id', $user->id)->exists();
                $check = $this->challenge->submission($request, $new, $first, (bool) $reasons, $this->guard->overages($user));
                if ($stop = $check->rejection()) {
                    throw new HttpResponseException($stop);
                }
                // The provider call can take several seconds. Do not reuse a stale grant.
                if ($check->outcome === 'verified') {
                    $user = $this->contributor($actor->id);
                    PostingEligibility::ensure($user);
                    if ($stop = $this->guard->inspect($user, $attempt)->rejection()) {
                        throw new HttpResponseException($stop);
                    }
                }
            }

            $target = $save($user);
            if ($reasons) {
                $this->gate->hold($target, $reasons, $assessment['sources']);
            }

            return $target->getKey();
        }, $this->guard->operationId($request));

        if ($stop = $result->decision->rejection()) {
            throw new HttpResponseException($stop);
        }

        return $result;
    }

    public function contributor(int $id): User
    {
        $user = User::withoutEagerLoads()->lockForUpdate()->find($id);
        abort_unless($user?->canSubmitContent() && !$user->to_be_logged_out && !$this->gate->suspended($user), 403, '目前帳號無法發言，請確認信箱驗證與發言權限。');

        return $user;
    }

    public function held(): JsonResponse
    {
        return response()->json(['status' => 'held', 'message' => '已送交人工複核，通過前不會公開。'], 202);
    }
}
