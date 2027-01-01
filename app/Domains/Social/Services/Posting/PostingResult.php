<?php

namespace App\Domains\Social\Services\Posting;

final readonly class PostingResult
{
    public function __construct(
        public PostingDecision $decision,
        public ?int $id = null,
        public bool $replayed = false,
    ) {
    }
}
