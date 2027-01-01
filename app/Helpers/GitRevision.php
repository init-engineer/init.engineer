<?php

namespace App\Helpers;

final class GitRevision
{
    public function __construct(private readonly string $file = __DIR__.'/../../deploy/revision')
    {
    }

    public function current(): ?string
    {
        if (!is_file($this->file) || is_link($this->file)) {
            return null;
        }

        // Read one byte beyond the longest supported object ID to reject trailing data.
        return self::validate(@file_get_contents($this->file, false, null, 0, 65));
    }

    public static function validate(string|false $value): ?string
    {
        return $value && preg_match('/\A(?!0+\z)[0-9a-f]{40}(?:[0-9a-f]{24})?\z/i', $value)
            ? strtolower($value)
            : null;
    }
}
