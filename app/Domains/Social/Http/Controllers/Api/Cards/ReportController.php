<?php

namespace App\Domains\Social\Http\Controllers\Api\Cards;

use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\ModerationCase;
use App\Domains\Social\Services\Moderation\ModerationGate;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ReportController extends Controller
{
    public function store(Request $request, Cards $card, ModerationGate $gate, ?int $comment = null): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', Rule::in(array_keys(ModerationCase::REPORTS))]]);
        $created = DB::transaction(function () use ($card, $comment, $request, $gate, $data) {
            $target = $comment === null ? Cards::lockForUpdate()->find($card->id)
                : $card->comments()->visible()->lockForUpdate()->find($comment);
            abort_unless($target && $gate->allows($target), 404);
            $case = ModerationCase::firstOrCreate(ModerationCase::keyFor($target));
            abort_if(in_array($case->state, ModerationCase::RESTRICTED, true), 404);
            $inserted = DB::table('social_moderation_reports')->insertOrIgnore([
                'case_id' => $case->id,
                'reporter' => hash_hmac('sha256', "report:{$case->id}:" . $request->user()->id, config('app.key')),
                'reason' => $data['reason'], 'created_at' => now(),
            ]);
            if ($inserted) {
                $case->update(['state' => 'open', 'action_id' => null]);
            }

            return (bool) $inserted;
        });

        return response()->json(['reported' => true, 'duplicate' => !$created]);
    }
}
