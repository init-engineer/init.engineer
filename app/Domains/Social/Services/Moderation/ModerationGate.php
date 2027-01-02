<?php

namespace App\Domains\Social\Services\Moderation;

use App\Domains\Auth\Models\User;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Comments;
use App\Domains\Social\Models\ModerationCase;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class ModerationGate
{
    public const SIGNALS = [
        'source_domain' => '惡意網域及其他風險', 'source_url' => '惡意目的網址', 'source_contact' => '惡意聯絡帳號',
        'rate_limit' => '短時間大量發言', 'duplicate' => '重複內容', 'repeat_link' => '重複導流',
        'repeat_contact' => '重複聯絡帳號', 'risk' => '其他風險',
        'solicit_chat' => '商業招攬及聯絡導流', 'solicit_url' => '商業招攬及網址導流',
        'solicit_text' => '利益誘導及私訊或留言招攬', 'repeat_reply' => '同篇多串重複招攬',
    ];

    public static function unrestricted(Builder $query): Builder
    {
        $model = $query->getModel();

        return $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('social_moderation_cases')
            ->where('kind', $model instanceof Cards ? 'card' : 'comment')
            ->whereColumn('target_id', $model->qualifyColumn('id'))
            ->whereIn('state', ModerationCase::RESTRICTED));
    }

    /** Call inside the insert transaction, before events or queue dispatch. Never pass observe-only results. */
    public function hold(Cards|Comments $target, array $reasons, array $sources = []): ModerationCase
    {
        $codes = array_values(array_intersect(array_keys(self::SIGNALS), array_filter($reasons, 'is_string')));
        $rules = app(SourceRules::class);
        $keys = $rules->identify($target->content, $sources);
        foreach ($sources as $hash => $kind) {
            if (is_string($kind) && isset(SourceRules::KINDS[$kind]) && preg_match('/^[a-f0-9]{64}$/D', $hash)) {
                $keys[$hash] = $kind;
            }
        }

        return DB::transaction(function () use ($target, $codes, $keys) {
            $this->target(ModerationCase::keyFor($target), true);
            $case = ModerationCase::lockForUpdate()->firstOrCreate(ModerationCase::keyFor($target));
            abort_unless(in_array($case->state, ['normal', 'open', 'held', 'cleared'], true), 409);
            $previous = $case->state === 'held' ? $case->signals : [];
            $case->update(['state' => 'held', 'action_id' => null, 'signals' => [
                'reasons' => array_values(array_unique(array_merge($previous['reasons'] ?? [], $codes ?: ['risk']))),
                'sources' => array_slice(($previous['sources'] ?? []) + $keys, 0, 12, true),
            ]]);

            return $case;
        });
    }

    public function target(array|ModerationCase $key, bool $lock = false): Cards|Comments
    {
        return $this->findTarget($key, $lock) ?? abort(404);
    }

    public function findTarget(array|ModerationCase $key, bool $lock = false): Cards|Comments|null
    {
        $query = match ($key['kind']) {
            'card' => Cards::withoutGlobalScope('moderation'),
            'comment' => Comments::query(),
            default => abort(404),
        };

        return $query->when($lock, fn ($q) => $q->lockForUpdate())->find($key['target_id']);
    }

    /** Re-query even for serialized jobs or stale instances. Crowd review stays separate. */
    public function allows(Cards|Comments $target): bool
    {
        if ($target instanceof Cards) {
            return Cards::whereKey($target->id)->publish()->exists();
        }

        $comment = Comments::visible()->find($target->id);
        if (!$comment || !Cards::whereKey($comment->card_id)->publish()->exists()) {
            return false;
        }

        return $comment->reply === null || Comments::visible()->where('card_id', $comment->card_id)
            ->whereNull('reply')->where('comment_id', $comment->reply)->exists();
    }

    public function mayNotify(Cards|Comments $target): bool
    {
        return $this->allows($target);
    }

    public function mayPublish(Cards $card): bool
    {
        return Cards::whereKey($card->id)->active()->publish()->exists();
    }

    public function owner(Cards|Comments $target): ?int
    {
        if ($target instanceof Cards) {
            return $target->model_type === User::class ? (int) $target->model_id : null;
        }

        // External platform IDs are never local identities.
        return (int) $target->platform_id === 1 && preg_match('/^[1-9][0-9]*$/D', (string) $target->user_id)
            ? (int) $target->user_id : null;
    }

    /** Imported comments have no local account. Missing local authors cannot regain visibility. */
    public function releasable(Cards|Comments $target): bool
    {
        if ($target->blockade || ($target instanceof Comments && !$target->active)) {
            return false;
        }
        if ($target instanceof Comments && (int) $target->platform_id !== 1) {
            return true;
        }
        $author = User::withoutEagerLoads()->lockForUpdate()->find($this->owner($target));

        return $author?->canSubmitContent() && !$this->suspended($author);
    }

    public function speakerKey(int $id): string
    {
        return hash_hmac('sha256', 'suspension:' . $id, config('app.key'));
    }

    public function suspended(User $user): bool
    {
        return DB::table('social_moderation_actions')->where('speaker', $this->speakerKey($user->id))
            ->whereNull('undone_at')->where('suspended_until', '>', now())
            ->when(DB::transactionLevel(), fn ($query) => $query->lockForUpdate())->exists();
    }
}
