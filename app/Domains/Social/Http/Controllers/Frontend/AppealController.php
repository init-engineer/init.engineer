<?php

namespace App\Domains\Social\Http\Controllers\Frontend;

use App\Domains\Auth\Models\User;
use App\Domains\Social\Models\ModerationCase;
use App\Domains\Social\Services\Moderation\ModerationGate;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AppealController extends Controller
{
    public function index(Request $request)
    {
        $id = $request->user()->id;
        $actions = DB::table('social_moderation_actions as a')
            ->join('social_moderation_cases as c', 'a.case_id', 'c.id')
            ->where('a.decision', '!=', 'approve')
            ->where(function ($query) use ($id) {
                $query->where(fn ($q) => $q->where('kind', 'card')->whereIn('target_id',
                    DB::table('social_cards')->select('id')->where('model_type', User::class)
                        ->where('model_id', $id)->whereNull('deleted_at')))
                    ->orWhere(fn ($q) => $q->where('kind', 'comment')->whereIn('target_id',
                        DB::table('social_comments')->select('id')->where('platform_id', 1)
                            ->where('user_id', (string) $id)->whereNull('deleted_at')));
            })
            ->select('a.id', 'a.decision', 'a.reason', 'a.created_at', 'a.appealed_at', 'a.upheld_at',
                'a.uphold_reason', 'a.undone_at', 'a.suspended_until', 'c.kind', 'c.target_id', 'c.action_id')
            ->latest('a.id')->paginate(15);

        return view('frontend.social.appeals', compact('actions'));
    }

    public function store(int $action, Request $request, ModerationGate $gate)
    {
        $data = $request->validate(['appeal' => ['required', Rule::in(array_keys(ModerationCase::APPEALS))]]);
        DB::transaction(function () use ($action, $request, $gate, $data) {
            $case = ModerationCase::where('action_id', $action)->firstOrFail();
            abort_unless($gate->owner($gate->target($case, true)) === $request->user()->id, 404);
            $updated = DB::table('social_moderation_actions')->where('id', $action)
                ->where('decision', '!=', 'approve')->whereNull('undone_at')->whereNull('appealed_at')
                ->update(['appeal' => $data['appeal'], 'appealed_at' => now()]);
            abort_unless($updated, 409);
        });

        return back()->withFlashSuccess('申訴已送交管理員複核。');
    }
}
