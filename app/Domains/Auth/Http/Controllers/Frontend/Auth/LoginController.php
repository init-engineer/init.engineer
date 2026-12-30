<?php

namespace App\Domains\Auth\Http\Controllers\Frontend\Auth;

use App\Domains\Auth\Events\User\UserLoggedIn;
use App\Http\Controllers\Controller;
use App\Rules\Captcha;
use Illuminate\Foundation\Auth\AuthenticatesUsers;
use Illuminate\Http\Request;
use Laragear\TwoFactor\TwoFactor;
use App\Rules\PasswordRules;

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
        $request->validate([
            $this->username() => ['required', 'max:255', 'string'],
            'password' => PasswordRules::login(),
            '2fa_code' => ['nullable', 'string', 'max:64'],
            'g-recaptcha-response' => Captcha::rules('login'),
        ], [
            'g-recaptcha-response.required' => __('validation.required', ['attribute' => 'captcha']),
        ]);
    }

    protected function attemptLogin(Request $request): bool
    {
        return $this->guard()->attemptWhen(
            $this->credentials($request),
            TwoFactor::hasCode(),
            $request->boolean('remember')
        );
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
        if (! $user->isActive()) {
            auth()->logout();

            return redirect()
                ->route('frontend.auth.login')
                ->withFlashDanger(__('Your account has been deactivated.'));
        }

        event(new UserLoggedIn($user));

        if (config('boilerplate.access.user.single_login')) {
            auth()->logoutOtherDevices($request->password);
        }
    }
}
