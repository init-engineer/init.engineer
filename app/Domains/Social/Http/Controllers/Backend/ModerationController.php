<?php

namespace App\Domains\Social\Http\Controllers\Backend;

use App\Domains\Social\Models\ModerationCase;
use App\Domains\Social\Services\Moderation\ModerationGate;
use App\Domains\Social\Services\Moderation\ReviewService;
use App\Domains\Social\Services\Moderation\SourceRules;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ModerationController extends Controller
{
    public function __construct(private ReviewService $review)
    {
    }

    public function index(Request $request)
    {
        $history = $request->boolean('history');
        $counts = DB::table('social_moderation_reports')->selectRaw('case_id, count(*) as total')->groupBy('case_id');
        $cases = ModerationCase::query()->from('social_moderation_cases as c')
            ->leftJoinSub($counts, 'reports', 'reports.case_id', 'c.id')
            ->leftJoin('social_moderation_actions as a', 'c.action_id', 'a.id')
            ->select('c.*')->selectRaw('coalesce(total, 0) as reports')
            ->selectRaw('case when a.appealed_at is not null and a.upheld_at is null then 1 else 0 end as appeal')
            ->when(!$history, fn ($q) => $q
                ->where(fn ($q) => $q->whereIn('state', ['held', 'open'])
                    ->orWhere(fn ($q) => $q->whereNotNull('a.appealed_at')->whereNull('a.upheld_at')))
                ->where(fn ($q) => $q->whereExists(fn ($q) => $q->from('social_cards')->selectRaw('1')
                    ->where('c.kind', 'card')->whereColumn('social_cards.id', 'c.target_id')->whereNull('deleted_at'))
                    ->orWhereExists(fn ($q) => $q->from('social_comments')->selectRaw('1')
                        ->where('c.kind', 'comment')->whereColumn('social_comments.id', 'c.target_id')->whereNull('deleted_at'))))
            ->orderByDesc('appeal')->orderByDesc('reports')->orderByDesc('c.updated_at')->orderByDesc('c.id')
            ->paginate(20)->withQueryString();
        $reasons = DB::table('social_moderation_reports')->whereIn('case_id', $cases->pluck('id'))
            ->select('case_id', 'reason')->distinct()->get()->groupBy('case_id');

        return view('backend.social.moderation.index', compact('cases', 'history', 'reasons'));
    }

    public function show(ModerationCase $case, Request $request, ModerationGate $gate)
    {
        $target = $gate->findTarget($case);
        $preview = $target ? $this->review->preview($case, $request->user(), $target) : collect();
        $reports = DB::table('social_moderation_reports')->where('case_id', $case->id)
            ->selectRaw('reason, count(*) as total')->groupBy('reason')->get();
        $actions = DB::table('social_moderation_actions')->where('case_id', $case->id)->latest('id')->get();
        $sources = $target ? $this->review->sources($case, $target) : [];
        $context = $target && $case->kind === 'comment' ? $target->card()->publish()->first() : null;
        $parent = $context && $target->reply !== null
            ? $context->comments()->visible()->whereNull('reply')->where('comment_id', $target->reply)->first() : null;

        return view('backend.social.moderation.show', compact('case', 'preview', 'reports', 'actions', 'sources', 'context', 'parent'));
    }

    public function decide(ModerationCase $case, Request $request)
    {
        $data = $request->validate([
            'selected' => ['required', 'array', 'min:1', 'max:21'],
            'selected.*' => ['required', 'string', 'distinct', 'regex:/^(card|comment):[1-9][0-9]{0,18}:[a-f0-9]{64}$/D'],
            'decision' => ['required', Rule::in(array_keys(ModerationCase::ACTIONS))],
            'reason' => ['required', Rule::in(array_keys(ModerationCase::REASONS))],
        ]);
        $this->review->decide($case, $request->user(), $data['selected'], $data['decision'], $data['reason']);

        return back()->withFlashSuccess('已處置 ' . count($data['selected']) . ' 則內容。各項處置可在案件紀錄中單獨復原。');
    }

    public function resolve(Request $request, int $action)
    {
        $data = $request->validate([
            'resolution' => ['required', Rule::in(['uphold', 'undo'])],
            'reason' => ['required', Rule::in(array_keys(ModerationCase::REASONS))],
        ]);
        $this->review->resolve($action, $request->user(), $data['reason'], $data['resolution'] === 'undo');

        return back()->withFlashSuccess('已記錄複核結果。');
    }

    public function sources()
    {
        $sources = DB::table('social_moderation_sources')->latest('updated_at')->latest('id')->paginate(20);
        $changes = DB::table('social_moderation_source_changes')->whereIn('source_id', $sources->pluck('id'))
            ->latest('id')->get()->groupBy('source_id');

        return view('backend.social.moderation.sources', compact('sources', 'changes'));
    }

    public function classify(Request $request, SourceRules $rules)
    {
        // Do not flash raw destinations or handles into session old input, even on validation error.
        $value = $request->post('value');
        $request->request->remove('value');
        $request->query->remove('value');
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(SourceRules::KINDS))],
            'classification' => ['required', Rule::in(array_keys(SourceRules::CLASSES))],
            'reason' => ['required', Rule::in(array_keys(ModerationCase::REASONS))],
            'digest' => ['nullable', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ]);
        $digest = $data['digest'] ?? null;
        if (!$digest && is_string($value) && strlen($value) <= 2048) {
            $digest = $rules->digest($data['kind'], $value);
        }
        if (!$digest) {
            return back()->withErrors(['value' => '請確認格式。網址需要明確路徑或查詢字串，不接受 IP。']);
        }
        $rules->classify($data['kind'], $digest, $data['classification'], $data['reason'], $request->user()->id);

        return back()->withFlashSuccess('已更新來源 ' . substr($digest, 0, 12) . '。');
    }
}
