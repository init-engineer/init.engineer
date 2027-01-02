<?php

namespace App\Domains\Social\Services\Posting;

/**
 * Only pass validated text and trusted local IDs. A non-null subject identifies an edit.
 */
final readonly class PostingAttempt
{
    private function __construct(
        public string $kind,
        public string $text,
        public ?int $cardId = null,
        public ?int $subjectId = null,
        public ?string $reply = null,
        public ?string $imageDigest = null,
        private ?array $style = null,
    ) {
    }

    public static function post(string $text, ?string $imageDigest = null, ?int $editId = null, ?array $style = null): self
    {
        return new self('post', $text, $editId, $editId, imageDigest: $imageDigest, style: $style);
    }

    public static function comment(string $text, int $cardId, ?string $reply = null, ?int $editId = null): self
    {
        return new self('comment', $text, $cardId, $editId, $reply);
    }

    public static function resend(?string $email = null): self
    {
        return new self('resend', $email ?? '');
    }

    public function fingerprint(string $key, bool $normalize = false): string
    {
        $text = $normalize ? trim(preg_replace('/[\p{Z}\s\p{Cf}]+/u', ' ', $this->text)) : $this->text;

        $fields = [
            $this->kind, $this->cardId, $this->subjectId, $this->reply, $this->imageDigest, $text,
        ];
        // Style identifies an exact receipt, never a normalized duplicate or promotion.
        if (!$normalize && $this->style !== null) {
            $fields[] = [$this->style['theme'], $this->style['font']];
        }

        return hash_hmac('sha256', json_encode($fields, JSON_THROW_ON_ERROR), $key);
    }
}
