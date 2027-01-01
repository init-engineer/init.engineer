<?php

namespace App\Domains\Auth\Http\Controllers\Frontend\Auth;

use App\Domains\Auth\Events\User\UserLoggedIn;
use App\Domains\Auth\Models\User;
use App\Domains\Auth\Services\UserService;
use Illuminate\Http\Request;
use Laragear\TwoFactor\TwoFactor;
use App\Http\Controllers\Controller;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use League\OAuth1\Client\Credentials\TemporaryCredentials;

/**
 * Class SocialController.
 *
 * @extends Controller
 */
class SocialController extends Controller
{
    /**
     * @param $provider
     *
     * @return \Symfony\Component\HttpFoundation\RedirectResponse
     */
    public function redirect($provider)
    {
        abort_unless(config("services.$provider.active"), 404);
        session()->forget(['login_challenge', 'social_challenge']);
        $response = Socialite::driver($provider)->redirect();

        // OAuth 1 uses an object internally. Keep only scalars in the encrypted JSON session.
        if ($provider === 'twitter' && ($temp = session()->pull('oauth.temp')) instanceof TemporaryCredentials) {
            session()->put('twitter_credentials', [$temp->getIdentifier(), $temp->getSecret()]);
        }

        return $response;
    }

    /**
     * @param $provider
     * @param  UserService  $userService
     *
     * @return \Illuminate\Http\RedirectResponse
     * @throws \App\Exceptions\GeneralException
     */
    public function callback($provider, UserService $userService)
    {
        abort_unless(config("services.$provider.active"), 404);
        session()->forget(['login_challenge', 'social_challenge']);
        if ($provider === 'twitter') {
            $credentials = session()->pull('twitter_credentials');
            abort_unless($credentials, 403);
            $temporary = new TemporaryCredentials();
            $temporary->setIdentifier($credentials[0]);
            $temporary->setSecret($credentials[1]);
            session()->put('oauth.temp', $temporary);
        }

        try {
            $user = $userService->registerProvider(Socialite::driver($provider)->user(), $provider);
        } catch (InvalidStateException $exception) {
            session()->increment($provider . '_socialite_attempt_count');

            if (session($provider . '_socialite_attempt_count') > 2) {
                return redirect('/');
            }

            return redirect(route('frontend.auth.social.login', $provider));
        } finally {
            session()->forget('oauth.temp');
        }

        if (! $user->isActive()) {
            auth()->logout();

            return redirect()
                ->route('frontend.auth.login')
                ->withFlashDanger(__('Your account has been deactivated.'));
        }

        if ($user->hasTwoFactorEnabled()) {
            session()->regenerate();
            session()->put('social_challenge', [
                'user' => $user->getKey(),
                'provider' => $provider,
                'provider_id' => (string) $user->provider_id,
                'expires' => now()->addMinutes(5)->timestamp,
            ]);

            return redirect()->route('frontend.auth.social.challenge');
        }

        return $this->completeLogin($user);
    }

    public function challenge(Request $request)
    {
        $pending = $request->session()->get('social_challenge');
        if (! $pending || $pending['expires'] <= now()->timestamp) {
            $request->session()->forget('social_challenge');

            return redirect()->route('frontend.auth.login');
        }

        if ($request->isMethod('get')) {
            return view('frontend.auth.social-challenge');
        }

        $request->validate(['2fa_code' => ['required', 'string', 'max:64']]);
        $user = User::find($pending['user']);
        if (! $user || ! $user->isActive() || ! $user->hasTwoFactorEnabled()
            || $pending['provider'] !== $user->provider || $pending['provider_id'] !== (string) $user->provider_id
            || ! TwoFactor::hasCode()($user)) {
            return redirect()->route('frontend.auth.social.challenge')->withErrors(['2fa_code' => __('auth.failed')]);
        }

        return $this->completeLogin($user);
    }

    private function completeLogin(User $user)
    {
        session()->forget('social_challenge');
        auth()->login($user);

        event(new UserLoggedIn($user));

        if (! $user->hasVerifiedEmail()) {
            if ($user->wasRecentlyCreated && filled($user->email)) {
                $user->sendEmailVerificationNotification();
            }

            return redirect()->route('frontend.auth.verification.notice');
        }

        return redirect()->intended(route(homeRoute()));
    }
}
