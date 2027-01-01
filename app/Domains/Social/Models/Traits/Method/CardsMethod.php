<?php

namespace App\Domains\Social\Models\Traits\Method;

use App\Domains\Auth\Models\User;

/**
 * Trait CardsMethod.
 */
trait CardsMethod
{
    /**
     * @return bool
     */
    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * @return bool
     */
    public function isInactive(): bool
    {
        return !$this->active;
    }

    /**
     * @return bool
     */
    public function isPublish(): bool
    {
        return !$this->blockade;
    }

    public function canBePublished(): bool
    {
        if ($this->trashed() || ! $this->isPublish() || $this->model_type !== User::class) {
            return false;
        }

        // Approval and queued delivery can happen long after submission.
        // Never reuse the author relation cached when the card was submitted.
        return $this->model()->without(['roles', 'permissions'])->first()?->canSubmitContent() ?? false;
    }

    /**
     * @return bool
     */
    public function isBlockade(): bool
    {
        return $this->blockade;
    }
}
