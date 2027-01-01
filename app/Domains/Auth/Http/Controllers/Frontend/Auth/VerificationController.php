<?php

namespace App\Domains\Auth\Http\Controllers\Frontend\Auth;

use App\Domains\Auth\Models\User;
use App\Domains\Social\Services\Posting\PostingAttempt;
use App\Domains\Social\Services\Posting\PostingGuard;
use App\Http\Controllers\Controller;
use App\Services\RiskChallenge;
use Illuminate\Foundation\Auth\VerifiesEmails;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Class VerificationController.
 *
 * @extends Controller
 */
class VerificationController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Email Verification Controller
    |--------------------------------------------------------------------------
    |
    | This controller is responsible for handling email verification for any
    | user that recently registered with the application. Emails may also
    | be re-sent if the user didn't receive the original email message.
    |
    */

    use VerifiesEmails {
        verify as private verifyCurrentAddress;
    }

    /**
     * Where to redirect users after login.
     *
     * @return string
     */
    public function redirectPath()
    {
        return route(homeRoute());
    }

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('signed')->only('verify');
        $this->middleware('throttle:6,1')->only('verify', 'resend');
    }

    /**
     * Show the email verification notice.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function show(Request $request)
    {
        return $request->user()->hasVerifiedEmail()
            ? redirect($this->redirectPath())
            : view('frontend.auth.verify');
    }

    public function verify(Request $request)
    {
        // An old signed link and a correction may arrive in separate tabs.
        // Verify the exact address under the same user lock as the correction.
        return DB::transaction(function () use ($request) {
            $user = $this->currentUser($request);
            abort_if(blank($user->email), 403);

            return $this->verifyCurrentAddress($request);
        });
    }

    public function resend(Request $request, PostingGuard $guard, RiskChallenge $challenge)
    {
        $user = $this->currentUser($request);
        if ($user->hasVerifiedEmail()) {
            return $this->alreadyVerified($request);
        }

        $original = $target = $user->email;
        if ($user->canProvideVerificationEmail() && (blank($user->email) || $request->has('email'))) {
            $target = $request->validate([
                'email' => ['bail', 'required', 'string', 'max:191', 'email', Rule::unique('users')->ignore($user)],
            ])['email'];
        }
        abort_if(blank($target), 422);

        $attempt = PostingAttempt::resend($target);
        $result = $guard->run($user, $attempt, function () use ($request, $guard, $challenge, $original, $target, $attempt) {
            $account = $this->pendingAccount($request, $original, $target);
            $risk = $challenge->resend(
                $request,
                config('risk_challenge.abnormal_resend') !== 'off' && $guard->resends($account) >= 2,
                config('risk_challenge.repeated_excess') === 'off' ? 0 : $guard->overages($account),
            );
            if ($stop = $risk->rejection()) {
                throw new HttpResponseException($stop);
            }
            if ($risk->outcome === 'verified') {
                $account = $this->pendingAccount($request, $original, $target);
                if ($stop = $guard->inspect($account, $attempt)->rejection()) {
                    throw new HttpResponseException($stop);
                }
            }
            if ($account->email !== $target) {
                $account->update(['email' => $target, 'email_verified_at' => null]);
            }

            // A committed acceptance consumes one slot. A lost response can
            // replay the receipt without sending another notification.
            DB::afterCommit(static function () use ($account, $target) {
                $latest = User::withoutEagerLoads()->useWritePdo()->find($account->getKey());
                if ($latest?->isActive() && !$latest->to_be_logged_out && !$latest->hasVerifiedEmail() && $latest->email === $target) {
                    $latest->sendEmailVerificationNotification();
                }
            });

            return 0;
        }, $guard->operationId($request));

        if ($stop = $result->decision->rejection()) {
            return $stop;
        }

        return $request->wantsJson() ? response()->json([], 202) : back()->with('resent', true);
    }

    private function currentUser(Request $request): User
    {
        $user = $request->user();
        $current = User::withoutEagerLoads()->lockForUpdate()->find($user->getKey());
        abort_unless($current?->isActive() && !$current->to_be_logged_out, 403);

        return $user->setRawAttributes($current->getAttributes(), true);
    }

    private function pendingAccount(Request $request, ?string $original, string $target): User
    {
        $account = $this->currentUser($request);
        if ($account->hasVerifiedEmail()) {
            throw new HttpResponseException($this->alreadyVerified($request));
        }
        abort_if($account->email !== $original && $account->email !== $target, 409);
        abort_if($account->email !== $target && !$account->canProvideVerificationEmail(), 403);

        return $account;
    }

    private function alreadyVerified(Request $request)
    {
        return $request->wantsJson() ? response()->noContent() : redirect($this->redirectPath());
    }
}
