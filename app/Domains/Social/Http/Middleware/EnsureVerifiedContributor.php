<?php

namespace App\Domains\Social\Http\Middleware;

use App\Domains\Auth\Models\User;
use App\Domains\Social\Services\Posting\PostingEligibility;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureVerifiedContributor
{
    public function handle(Request $request, Closure $next, ?string $purpose = null): Response
    {
        // Read the current account even when the session predates an address change.
        $user = User::query()->without(['roles', 'permissions'])->find($request->user()->getKey());
        if ($user?->canSubmitContent()) {
            if ($purpose === 'contribution') {
                PostingEligibility::ensure($user);
            }

            return $next($request);
        }

        abort_unless($user?->isActive(), 403, __('Your account has been deactivated.'));

        $message = __('Verify your email address before submitting a post or comment.');
        $notice = route('frontend.auth.verification.notice');

        if ($request->expectsJson()) {
            return response()->json([
                'code' => 'email_verification_required',
                'message' => $message,
                'redirect' => $notice,
            ], 403);
        }

        return redirect()->guest($notice)->withFlashWarning($message);
    }
}
