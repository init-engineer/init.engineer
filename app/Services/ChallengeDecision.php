<?php

namespace App\Services;

use Illuminate\Http\JsonResponse;

final readonly class ChallengeDecision
{
    /** @param array<string, string> $matches Internal rule => mode. Never send to the browser. */
    public function __construct(public array $matches, public string $outcome)
    {
    }

    // A null response only clears this check. All other gates still apply.
    public function rejection(): ?JsonResponse
    {
        if (in_array($this->outcome, ['clear', 'observed', 'verified'], true)) {
            return null;
        }

        $retry = in_array($this->outcome, ['required', 'invalid', 'expired_or_duplicate'], true);

        return response()->json([
            'code' => 'risk_challenge',
            'status' => $this->outcome,
            'site_key' => $retry ? config('boilerplate.access.captcha.configs.site_key') : null,
            'message' => match ($this->outcome) {
                'required' => '請完成人機驗證再送出。',
                'invalid' => '人機驗證未通過，請重新驗證。',
                'expired_or_duplicate' => '驗證已過期或使用過，請重新驗證。',
                default => '人機驗證服務暫時無法使用，請稍後再試。',
            },
        ], $retry ? 422 : 503, ['Cache-Control' => 'private, no-store']);
    }
}
