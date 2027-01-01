<?php

namespace App\Domains\Auth\Services;

use App\Domains\Auth\Models\User;
use App\Domains\Social\Services\Posting\PostingDecision;
use App\Services\RiskChallenge;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

final class RegistrationGuard
{
    private const WINDOW = 600;
    private const GLOBAL = 'registration:recent';

    public function __construct(private readonly RiskChallenge $challenge)
    {
    }

    /** A receipt acknowledges creation only. It never authenticates a guest. */
    public function run(Request $request, ?string $operationId, Closure $validate, Closure $create): User|JsonResponse
    {
        $session = 'registration:'.hash_hmac('sha256', $request->session()->getId(), app('encrypter')->getKey());
        $burst = config('risk_challenge.registration_burst');
        $excess = config('risk_challenge.repeated_excess');
        $enforce = $burst === 'enforce' || $excess === 'enforce';
        $attempt = fn () => $this->attempt($request, $session, $operationId, $validate, $create);

        if (!$enforce && $operationId === null) {
            return $attempt();
        }

        try {
            return Cache::lock($session.':lock', 30)->block(10, $attempt);
        } catch (LockTimeoutException) {
            return response()->json(['message' => '註冊請求正在處理，請稍後再試。'], 503);
        }
    }

    private function attempt(Request $request, string $session, ?string $operationId, Closure $validate, Closure $create): User|JsonResponse
    {
        if ($operationId !== null) {
            $receipt = $session.':'.strtolower($operationId);
            // The same guest, operation and signup target may retrieve the
            // original empty response even after the email becomes non-unique.
            $identity = json_encode([$request->post('name'), $request->post('email')]);
            $target = hash_hmac('sha256', $receipt.$identity, app('encrypter')->getKey());
            if (($previous = Cache::get($receipt)) !== null) {
                return hash_equals($previous, $target)
                    ? new JsonResponse([], 201)
                    : (new PostingDecision(conflict: true))->rejection();
            }
        }

        $data = $validate();
        $burst = config('risk_challenge.registration_burst');
        $excess = config('risk_challenge.repeated_excess');
        $track = $burst !== 'off' || $excess !== 'off';
        if ($track) {
            $prior = $this->recent($session, $burst === 'enforce' || $excess === 'enforce');
            $site = $burst === 'off' ? [] : $this->recent(self::GLOBAL, $burst === 'enforce');
            // At least two recent registrations site-wide plus an earlier
            // success from this same guest session. No IP bucket is used.
            // Independently count completions beyond two in the session.
            $decision = $this->challenge->registration($request, count($site) >= 2, $prior !== [], max(0, count($prior) - 2));
            if ($stop = $decision->rejection()) {
                return $stop;
            }
        }

        $user = $create($data);
        // Cache failures after creation must not suppress Registered or
        // replay account creation. The users.email unique key still applies.
        if ($operationId !== null) {
            rescue(static fn () => Cache::put($receipt, $target, config('posting_guard.receipt_seconds')), report: false);
        }
        if ($track) {
            $this->record($session, 4);
            if ($burst !== 'off') {
                $this->record(self::GLOBAL, 2);
            }
        }

        return $user;
    }

    private function recent(string $key, bool $enforce): array
    {
        $read = static fn () => array_filter(Cache::get($key, []), static fn ($time) => $time > now()->timestamp - self::WINDOW);

        return $enforce ? $read() : rescue($read, [], report: false);
    }

    private function record(string $key, int $limit): void
    {
        $append = function () use ($key, $limit) {
            $history = $this->recent($key, false);
            $history[] = now()->timestamp;
            Cache::put($key, array_slice($history, -$limit), self::WINDOW);
        };
        if ($key === self::GLOBAL && config('risk_challenge.registration_burst') === 'enforce') {
            rescue(static fn () => Cache::lock($key.':lock', 5)->block(1, $append), report: false);
        } else {
            rescue($append, report: false);
        }
    }
}
