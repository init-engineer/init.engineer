<?php

namespace App\Services;

use App\Rules\Captcha;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Use trusted server-side signals only. Count distinct previous over-limit events
 * for the same account/session/target in the quota window, never an IP bucket.
 */
final class RiskChallenge
{
    // Call after the registration validator (including the optional existing Captcha rule).
    public function registration(Request $request, bool $burst, bool $corroborated, int $actorOverages): ChallengeDecision
    {
        return $this->evaluate($request, [
            'registration_burst' => $burst && $corroborated,
            'repeated_excess' => $actorOverages >= 2,
        ], (bool) config('boilerplate.access.captcha.registration'));
    }

    public function resend(Request $request, bool $abnormalAccountResend, int $actorOverages): ChallengeDecision
    {
        return $this->evaluate($request, [
            'abnormal_resend' => $abnormalAccountResend,
            'repeated_excess' => $actorOverages >= 2,
        ]);
    }

    public function submission(
        Request $request,
        bool $newAccount,
        bool $firstSubmission,
        bool $highRisk,
        int $actorOverages,
    ): ChallengeDecision {
        return $this->evaluate($request, [
            'first_submission' => $newAccount && $firstSubmission && $highRisk,
            'repeated_excess' => $actorOverages >= 2,
        ]);
    }

    private function evaluate(Request $request, array $signals, bool $existingRegistration = false): ChallengeDecision
    {
        $matches = [];
        foreach ($signals as $rule => $hit) {
            $mode = config('risk_challenge.'.$rule);
            if ($hit && $mode !== 'off') {
                $matches[$rule] = $mode === 'enforce' ? 'enforce' : 'observe';
            }
        }

        $decision = $this->verify($request, $matches, $existingRegistration);
        foreach ($matches as $rule => $mode) {
            // Use fixed categories only. A separate enforcing rule may use a
            // token on the same request, but observed matches remain passive.
            $outcome = $mode === 'observe' ? 'observed' : $decision->outcome;
            rescue(static function () use ($mode, $rule, $outcome) {
                $key = 'challenge:'.now()->toDateString().":$mode:$rule:$outcome";
                Cache::add($key, 0, now()->addDays(7));
                Cache::increment($key);
            }, report: false);
        }

        return $decision;
    }

    private function verify(Request $request, array $matches, bool $existingRegistration): ChallengeDecision
    {
        if (! in_array('enforce', $matches, true)) {
            return new ChallengeDecision($matches, $matches ? 'observed' : 'clear');
        }

        $host = parse_url((string) config('app.url'), PHP_URL_HOST);
        $keys = config('boilerplate.access.captcha.configs');
        if (! $host || ! is_string($keys['site_key'] ?? null) || blank($keys['site_key'])
            || ! is_string($keys['secret_key'] ?? null) || blank($keys['secret_key'])) {
            return new ChallengeDecision($matches, 'misconfigured');
        }

        if ($existingRegistration) {
            // Never infer a pass from a client field or the registration switch alone.
            $verifiedHost = $request->attributes->get(Captcha::class);
        } else {
            // Read from the POST body only. Do not accept a token in a URL.
            $token = $request->post('g-recaptcha-response');
            if ($token === null || $token === '') {
                return new ChallengeDecision($matches, 'required');
            }
            if (! is_string($token) || strlen($token) > 4096 || trim($token) === '') {
                return new ChallengeDecision($matches, 'invalid');
            }

            $result = Captcha::siteVerify($token);
            if (($result['success'] ?? null) !== true || ! empty($result['error-codes'])) {
                return new ChallengeDecision($matches, $this->failure($result));
            }
            $verifiedHost = $result['hostname'] ?? null;
        }

        return new ChallengeDecision($matches, is_string($verifiedHost) && strcasecmp($host, $verifiedHost) === 0
            ? 'verified' : 'unavailable');
    }

    private function failure(?array $result): string
    {
        $errors = $result['error-codes'] ?? [];
        if (($result['success'] ?? null) !== false || ! is_array($errors)) {
            return 'unavailable';
        }
        if (in_array('invalid-input-secret', $errors, true) || in_array('missing-input-secret', $errors, true)) {
            return 'misconfigured';
        }
        // Google enforces single use and the two-minute expiry with the same code.
        if (in_array('timeout-or-duplicate', $errors, true)) {
            return 'expired_or_duplicate';
        }

        return ! $errors || in_array('invalid-input-response', $errors, true) ? 'invalid' : 'unavailable';
    }
}
