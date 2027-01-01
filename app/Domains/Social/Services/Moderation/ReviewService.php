<?php

namespace App\Domains\Social\Services\Moderation;

use App\Domains\Auth\Models\User;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Comments;
use App\Domains\Social\Models\ModerationCase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ReviewService
{
    public function __construct(private ModerationGate $gate, private SourceRules $rules)
    {
    }

    private function recent(Cards|Comments $target): Collection
    {
        $rows = collect([$target]);
        if (!$owner = $this->gate->owner($target)) {
            return $rows;
        }

        // Never join by avatar, display name, IP, or a remote platform user ID.
        $cards = Cards::withoutGlobalScope('moderation')->where('model_type', User::class)->where('model_id', $owner);
        $comments = Comments::where('platform_id', 1)->where('user_id', (string) $owner);
        foreach ([$cards, $comments] as $query) {
            $rows = $rows->concat($query->where('created_at', '>=', now()->subDays(7))->latest('id')->limit(10)->get());
        }

        return $rows->unique(fn ($row) => $row->getTable() . ':' . $row->id)->values();
    }

    public function preview(ModerationCase $case, User $admin, Cards|Comments|null $target = null): Collection
    {
        $rows = $this->recent($target ?? $this->gate->target($case));
        $records = ModerationCase::where(function ($query) use ($rows) {
            foreach ($rows as $row) {
                $query->orWhere(ModerationCase::keyFor($row));
            }
        })->get()->keyBy(fn ($record) => $record->kind . ':' . $record->target_id);

        return $rows->map(function ($row) use ($case, $admin, $records) {
            $record = $records->get(ModerationCase::keyFor($row)['kind'] . ':' . $row->id);
            $state = $record?->state ?? 'normal';

            return [
                'label' => ($row instanceof Cards ? '文章' : ($row->reply === null ? '留言' : '回覆')) . ' #' . $row->id,
                'text' => SourceRules::excerpt($row->content), 'time' => $row->created_at,
                'state' => ModerationCase::STATES[$state], 'active' => $row->active,
                'case_id' => $record?->id,
                'token' => $this->selectable($row, $state) ? $this->token($case, $admin, $row, $record) : null,
            ];
        });
    }

    private function selectable(Cards|Comments $row, string $state): bool
    {
        return !$row->blockade && ($row instanceof Cards || $row->active)
            && in_array($state, ['normal', 'open', 'held', 'cleared'], true);
    }

    // An opaque selection binds the preview to its operator, anchor, exact content and last decision.
    private function token(ModerationCase $case, User $admin, Cards|Comments $row, ?ModerationCase $record): string
    {
        $key = ModerationCase::keyFor($row);
        $revision = [$case->id, $admin->id, $key, $this->gate->owner($row), $row->content, $row->active,
            $row->blockade, $row->uuid, $row->updated_at, $record?->id, $record?->revision,
            $row instanceof Cards ? $row->picture : [$row->card_id, $row->reply]];

        return $key['kind'] . ':' . $row->id . ':' . hash_hmac('sha256', json_encode($revision, JSON_THROW_ON_ERROR), config('app.key'));
    }

    public function decide(ModerationCase $case, User $admin, array $selected, string $decision, string $reason): void
    {
        DB::transaction(function () use ($case, $admin, $selected, $decision, $reason) {
            $batch = (string) Str::uuid();
            $anchor = $this->gate->target($case, true);
            $owner = $this->gate->owner($anchor);
            sort($selected);
            foreach ($selected as $selection) {
                [$kind, $id] = explode(':', $selection);
                $key = ['kind' => $kind, 'target_id' => (int) $id];
                $row = $this->gate->target($key, true);
                $record = ModerationCase::where($key)->lockForUpdate()->first();
                $state = $record?->state ?? 'normal';
                $sameOwner = $owner && $owner === $this->gate->owner($row);
                if ((!$row->is($anchor) && (!$sameOwner || !$row->created_at?->gte(now()->subDays(7))))
                    || !$this->selectable($row, $state) || !hash_equals($this->token($case, $admin, $row, $record), $selection)) {
                    throw ValidationException::withMessages(['selected' => '選取範圍或內容已變更，請重新預覽。']);
                }

                if ($decision === 'approve' && !$this->gate->releasable($row)) {
                    throw ValidationException::withMessages(['decision' => '作者或內容目前不可放行，整批未變更。']);
                }
                if ($decision === 'suspend' && $sameOwner) {
                    User::withoutEagerLoads()->lockForUpdate()->findOrFail($owner);
                }

                $next = match (true) {
                    $decision === 'approve' && in_array($state, ['held', 'open'], true) => 'cleared',
                    $decision === 'reject' && $state === 'held' => 'rejected',
                    $decision === 'cancel' && $row instanceof Cards && !$row->active => 'cancelled',
                    $decision === 'hide' => 'hidden',
                    $decision === 'suspend' && $sameOwner && $owner !== $admin->id => 'hidden',
                    default => throw ValidationException::withMessages(['decision' => '所選內容不適用這項處置，整批未變更。']),
                };

                $record ??= ModerationCase::create($key + ['state' => $state]);
                $action = DB::table('social_moderation_actions')->insertGetId([
                    'case_id' => $record->id, 'actor_id' => $admin->id, 'batch' => $batch,
                    'decision' => $decision, 'reason' => $reason, 'previous_state' => $state,
                    'was_active' => $row->active, 'created_at' => now(),
                    'speaker' => $decision === 'suspend' ? $this->gate->speakerKey($owner) : null,
                    'suspended_until' => $decision === 'suspend' ? now()->addDay() : null,
                ]);
                $record->update(['state' => $next, 'action_id' => $action]);
            }
        }, 3);
    }

    public function resolve(int $actionId, User $admin, string $reason, bool $undo): void
    {
        DB::transaction(function () use ($actionId, $admin, $reason, $undo) {
            $action = DB::table('social_moderation_actions')->find($actionId);
            abort_if(!$action, 404);
            $case = ModerationCase::findOrFail($action->case_id);
            $row = $this->gate->target($case, true);
            $case = ModerationCase::lockForUpdate()->findOrFail($action->case_id);
            $query = DB::table('social_moderation_actions')->where('id', $actionId);
            $action = $query->lockForUpdate()->first();
            abort_if((int) $case->action_id !== $actionId || $action->undone_at, 409);

            if (!$undo) {
                abort_if(!$action->appealed_at || $action->upheld_at, 409);
                $query->update(['upheld_by' => $admin->id, 'upheld_at' => now(), 'uphold_reason' => $reason]);

                return;
            }

            // No writes to the underlying post, its active/blockade flags, votes, files or deleted_at.
            // A separate takedown or publication change must never turn into public content via undo.
            $previous = $action->previous_state;
            $query->update(['undone_by' => $admin->id, 'undone_at' => now(), 'undo_reason' => $reason]);
            if ((bool) $action->was_active !== $row->active || !$this->gate->releasable($row)) {
                $previous = 'held';
            }
            $case->update(['state' => $previous, 'action_id' => null]);
        }, 3);
    }

    public function sources(ModerationCase $case, Cards|Comments $target): array
    {
        $keys = ($case->signals['sources'] ?? []) + $this->rules->identify($target->content);
        $classes = DB::table('social_moderation_sources')->whereIn('digest', array_keys($keys))->pluck('classification', 'digest');

        return collect($keys)->map(fn ($kind, $hash) => [
            'kind' => $kind, 'classification' => $classes[$hash] ?? 'unknown',
        ])->all();
    }
}
