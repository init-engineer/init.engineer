<?php

namespace App\Domains\Auth\Http\Controllers\Frontend\Auth;

use App\Domains\Auth\Events\User\UserLoggedIn;
use App\Domains\Auth\Models\User;
use App\Http\Controllers\Controller;
use App\Rules\Captcha;
use App\Rules\PasswordRules;
use Illuminate\Auth\Events\OtherDeviceLogout;
use Illuminate\Foundation\Auth\AuthenticatesUsers;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Laragear\TwoFactor\TwoFactor;

/**
 * Class LoginController.
 *
 * @extends Controller
 */
class LoginController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Login Controller
    |--------------------------------------------------------------------------
    |
    | This controller handles authenticating users for the application and
    | redirecting them to your home screen. The controller uses a trait
    | to conveniently provide its functionality to your applications.
    |
    */

    use AuthenticatesUsers;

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
     * Show the application's login form.
     *
     * @return \Illuminate\Contracts\View\Factory|\Illuminate\View\View
     */
    public function showLoginForm(Request $request)
    {
        $request->session()->forget(['login_challenge', 'social_challenge']);

        $redirect = $request->input('redirect');
        if (is_string($redirect) && str_starts_with($redirect, '/')
            && ! str_starts_with($redirect, '//') && ! preg_match('/[\\\\\x00-\x1f\x7f]/', $redirect)) {
            $request->session()->put('url.intended', $redirect);
        }

        return view('frontend.auth.login');
    }

    /**
     * Validate the user login request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return void
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    protected function validateLogin(Request $request)
    {
        $request->session()->forget(['login_challenge', 'social_challenge']);

        $request->validate([
            $this->username() => ['required', 'max:255', 'string'],
            'password' => PasswordRules::login(),
            'g-recaptcha-response' => Captcha::rules('login'),
        ], [
            'g-recaptcha-response.required' => __('validation.required', ['attribute' => 'captcha']),
        ]);
    }

    protected function attemptLogin(Request $request): bool
    {
        $remember = $request->boolean('remember');

        // attemptWhen calls this only after validating the password, before creating a login session.
        return $this->guard()->attemptWhen($this->credentials($request), function (User $user) use ($request, $remember) {
            if (! $user->isActive()) {
                throw new HttpResponseException(redirect()->route('frontend.auth.login')
                    ->withFlashDanger(__('Your account has been deactivated.')));
            }

            if (! $user->hasTwoFactorEnabled()) {
                return true;
            }

            // The password is available only here, including for single-login hash rotation.
            $this->guard()->getProvider()->rehashPasswordIfRequired(
                $user, $this->credentials($request), config('boilerplate.access.user.single_login')
            );
            $request->session()->regenerate(true);
            $request->session()->put('login_challenge', [
                'user' => $user->getKey(),
                'factor' => $user->twoFactorAuth->getKey(),
                'changed' => $user->password_changed_at?->timestamp,
                'remember' => $remember,
                'expires' => now()->addMinutes(5)->timestamp,
            ]);

            throw new HttpResponseException(redirect()->route('frontend.auth.login.challenge'));
        }, $remember);
    }

    public function challenge(Request $request)
    {
        $pending = $request->session()->get('login_challenge');
        $user = $pending && $pending['expires'] > now()->timestamp ? User::find($pending['user']) : null;
        if (! $user || ! $user->isActive() || ! $user->hasTwoFactorEnabled()
            || $pending['factor'] !== $user->twoFactorAuth->getKey()
            || $pending['changed'] !== $user->password_changed_at?->timestamp) {
            $request->session()->forget('login_challenge');

            return redirect()->route('frontend.auth.login');
        }

        if ($request->isMethod('get')) {
            return view('frontend.auth.social-challenge');
        }

        // Use the same account/IP throttle as the password step, regardless of submitted fields.
        $request->merge([$this->username() => $user->email]);
        if ($this->hasTooManyLoginAttempts($request)) {
            $this->fireLockoutEvent($request);

            return $this->sendLockoutResponse($request);
        }

        $request->validate(['2fa_code' => ['required', 'string', 'max:64']]);
        if (! TwoFactor::hasCode()($user)) {
            $this->incrementLoginAttempts($request);

            return redirect()->route('frontend.auth.login.challenge')
                ->withErrors(['2fa_code' => '驗證碼或復原碼錯誤，請再試一次。']);
        }

        $request->session()->forget('login_challenge');
        $this->guard()->login($user, $pending['remember']);
        $request->session()->put('auth.password_confirmed_at', time());

        return $this->sendLoginResponse($request);
    }

    /**
     * The user has been authenticated.
     *
     * @param  Request  $request
     * @param $user
     *
     * @return mixed
     */
    protected function authenticated(Request $request, $user)
    {
        event(new UserLoggedIn($user));

        if (config('boilerplate.access.user.single_login')) {
            if ($request->routeIs('frontend.auth.login.challenge')) {
                event(new OtherDeviceLogout(auth()->getDefaultDriver(), $user));
            } else {
                auth()->logoutOtherDevices($request->password);
            }
        }
    }
}
