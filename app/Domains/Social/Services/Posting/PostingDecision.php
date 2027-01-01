<?php

namespace App\Domains\Social\Services\Posting;

use Illuminate\Http\JsonResponse;

/** Internal only. Never serialize rule names or observations into a public response. */
final readonly class PostingDecision
{
    public function __construct(
        public array $observed = [],
        public array $riskSignals = [],
        public array $reviewReasons = [],
        public int $retryAfter = 0,
        public bool $conflict = false,
    ) {
    }

    public function rejected(): bool
    {
        return $this->retryAfter > 0 || $this->conflict;
    }

    public function rejection(): ?JsonResponse
    {
        if ($this->conflict) {
            return response()->json([
                'message' => '這次操作已送出過其他內容，請確認後重新送出。',
                'preserve_input' => true,
            ], 409);
        }

        if (!$this->retryAfter) {
            return null;
        }

        return response()->json([
            'message' => "送出次數過多或內容重複，請於 {$this->retryAfter} 秒後再試。",
            'retry_after' => $this->retryAfter,
            'preserve_input' => true,
        ], 429, ['Retry-After' => (string) $this->retryAfter, 'Cache-Control' => 'no-store']);
    }
}
