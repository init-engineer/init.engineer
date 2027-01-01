<?php

namespace App\Domains\Social\Services\Posting;

use App\Domains\Auth\Models\User;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;

final class PostingGuard
{
    private const TABLE = 'social_posting_events';

    public function operationId(Request $request): ?string
    {
        $id = $request->header('Idempotency-Key');
        if ($id !== null && !Str::isUuid($id)) {
            throw ValidationException::withMessages(['operation' => '請確認操作識別碼。']);
        }

        return $id;
    }

    public function overages(User $actor): int
    {
        return $this->recentCount($actor, 'overage', 'repeated_excess');
    }

    public function resends(User $actor): int
    {
        return $this->recentCount($actor, 'resend', 'abnormal_resend');
    }

    private function recentCount(User $actor, string $kind, string $rule): int
    {
        $count = fn () => $this->active($actor, self::clock())->where('kind', $kind)->count();

        return match (config('risk_challenge.'.$rule)) {
            'off' => 0,
            'enforce' => $count(),
            default => rescue($count, 0, report: false),
        };
    }

    /** Advisory only. No reservation, receipt, metric or external action. */
    public function inspect(User $actor, PostingAttempt $attempt): PostingDecision
    {
        $now = self::clock();
        $inspect = fn () => $this->window($actor, $attempt, $now)->decide($this->active($actor, $now));

        return in_array('enforce', PostingWindow::modes($attempt), true)
            ? $inspect()
            : rescue($inspect, new PostingDecision(), report: false);
    }

    /**
     * Run once around the actual local write. The callback must return its numeric
     * primary key (0 for a successful resend) or throw to roll back the operation.
     *
     * @param Closure(PostingDecision): int $write
     */
    public function run(User $actor, PostingAttempt $attempt, Closure $write, ?string $operationId = null): PostingResult
    {
        if ($operationId !== null && !Str::isUuid($operationId)) {
            throw new InvalidArgumentException('Invalid operation UUID.');
        }

        $modes = PostingWindow::modes($attempt);
        if ($operationId === null && !in_array('enforce', $modes, true)) {
            // Never let observer storage failure roll back a successful write.
            // Keep the real callback outside rescue; application errors must propagate.
            $allow = new PostingDecision();
            $id = DB::transaction(function () use ($actor, $attempt, $write, $allow) {
                if (DB::getDriverName() === 'sqlite') {
                    DB::table('users')->where('id', $actor->id)->update(['id' => DB::raw('id')]);
                }

                return $this->save($attempt, $write, $allow);
            });
            $result = new PostingResult($allow, $id);
            if (in_array('observe', $modes, true)) {
                $result = rescue(fn () => $this->record($actor, $attempt, fn () => $id, null), $result, report: false);
            }
        } else {
            $result = $this->record($actor, $attempt, $write, $operationId);
        }

        if (!$result->replayed) {
            $this->countHits($result->decision);
        }

        return $result;
    }

    private function record(User $actor, PostingAttempt $attempt, Closure $write, ?string $operationId): PostingResult
    {
        return DB::transaction(function () use ($actor, $attempt, $write, $operationId) {
            // SQLite ignores FOR UPDATE. Take its write lock before the first read,
            // including when the account has never submitted anything.
            if (DB::getDriverName() === 'sqlite') {
                $this->events($actor)->where('expires_us', '<=', self::clock())->delete();
            }
            $account = User::withoutEagerLoads()->lockForUpdate()->findOrFail($actor->getKey(), ['id', 'created_at']);
            $now = self::clock();
            $receipt = null;
            if ($operationId !== null) {
                $receipt = hash_hmac('sha256', 'receipt:'.strtolower($operationId), $this->key($account));
                $previous = $this->active($account, $now)->where('kind', 'receipt')->where('digest', $receipt)->first();
                if ($previous) {
                    $data = json_decode($previous->details, true, flags: JSON_THROW_ON_ERROR);
                    if ($data['payload'] !== $attempt->fingerprint($this->key($account))) {
                        return new PostingResult(new PostingDecision(conflict: true));
                    }

                    return new PostingResult(new PostingDecision(reviewReasons: $data['review']), $previous->subject_id, true);
                }
            }

            $window = $this->window($account, $attempt, $now);
            $decision = $window->decide($this->active($account, $now));
            if ($decision->rejected()) {
                // Track actual refusals only. A retry of one UUID is not a second excess.
                if (config('risk_challenge.repeated_excess') !== 'off'
                    && (!$receipt || !$this->active($account, $now)->where('kind', 'overage')->where('digest', $receipt)->exists())) {
                    $seconds = max(array_map(fn ($rule) => config("posting_guard.rules.$rule.seconds", 0), $decision->riskSignals));
                    DB::table(self::TABLE)->insert([
                        'actor_id' => $account->id, 'kind' => 'overage', 'digest' => $receipt,
                        'occurred_us' => $now, 'expires_us' => $now + $seconds * 1_000_000,
                    ]);
                }

                return new PostingResult($decision);
            }

            $id = $this->save($attempt, $write, $decision);

            if ($attempt->subjectId !== null) {
                // Also retire a previous signal when the edit removes all links.
                $this->events($account)->where('kind', 'signal_'.$attempt->kind)->where('subject_id', $id)->delete();
            }
            // A successful captcha or image render may take seconds. Count from
            // acceptance so the gap and the full receipt lifetime remain intact.
            $now = self::clock();
            $events = $window->events($id);
            if ($receipt !== null) {
                $events[] = ['receipt', config('posting_guard.receipt_seconds'), [
                    'digest' => $receipt,
                    'subject_id' => $id,
                    'details' => json_encode([
                        'payload' => $attempt->fingerprint($this->key($account)),
                        'review' => $decision->reviewReasons,
                    ], JSON_THROW_ON_ERROR),
                ]];
            }
            foreach ($events as [$kind, $seconds, $fields]) {
                DB::table(self::TABLE)->insert($fields + [
                    'actor_id' => $account->getKey(),
                    'kind' => $kind,
                    'occurred_us' => $now,
                    'expires_us' => $now + $seconds * 1_000_000,
                ]);
            }

            return new PostingResult($decision, $id);
        });
    }

    private function save(PostingAttempt $attempt, Closure $write, PostingDecision $decision): int
    {
        $id = $write($decision);
        if (!is_int($id) || ($attempt->kind === 'resend' ? $id !== 0 : $id <= 0)
            || ($attempt->subjectId !== null && $id !== $attempt->subjectId)) {
            throw new LogicException('Expected the saved local ID or 0 for a successful resend.');
        }

        return $id;
    }

    public static function prune(): int
    {
        return DB::table(self::TABLE)->where('expires_us', '<=', self::clock())->delete();
    }

    private static function clock(): int
    {
        return (int) now()->format('Uu');
    }

    private function window(User $actor, PostingAttempt $attempt, int $now): PostingWindow
    {
        // A missing legacy timestamp is not evidence of a new registration.
        $until = $actor->created_at
            ? ($actor->created_at->getTimestamp() + config('posting_guard.new_account_seconds')) * 1_000_000
            : 0;

        return new PostingWindow($attempt, $now, $until, $this->key($actor));
    }

    private function key(User $actor): string
    {
        return hash_hmac('sha256', 'posting:'.$actor->getKey(), app('encrypter')->getKey(), true);
    }

    private function events(User $actor): Builder
    {
        return DB::table(self::TABLE)->where('actor_id', $actor->getKey());
    }

    private function active(User $actor, int $now): Builder
    {
        $query = $this->events($actor)->where('occurred_us', '<=', $now)->where('expires_us', '>', $now);
        // An outer MySQL transaction may already have a repeatable-read snapshot
        // from before this account's lock was acquired. Use a current read there.
        if (DB::transactionLevel() > 1 && DB::getDriverName() === 'mysql') {
            $query->lockForUpdate();
        }

        return $query;
    }

    /** Approximate daily calibration only. Cache availability never decides admission. */
    private function countHits(PostingDecision $decision): void
    {
        foreach (['observe' => $decision->observed, 'enforce' => $decision->riskSignals] as $mode => $hits) {
            foreach ($hits as $rule) {
                rescue(static function () use ($mode, $rule) {
                    $key = 'posting:'.now()->toDateString().":$mode:$rule";
                    Cache::add($key, 0, now()->addDays(7));
                    Cache::increment($key);
                }, report: false);
            }
        }
    }
}
