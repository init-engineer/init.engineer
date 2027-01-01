<?php

namespace App\Domains\Social\Models\Traits\Method;

use App\Domains\Auth\Models\User;
use App\Domains\Social\Services\Moderation\ModerationGate;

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

        // Ignore cached relations and stale models held by queue workers.
        $current = self::publish()->find($this->id, ['id', 'model_type', 'model_id']);
        if (!$current || $current->model_type !== User::class || $current->model_id !== $this->model_id) {
            return false;
        }

        $author = User::withoutEagerLoads()->find($current->model_id);

        return $author?->canSubmitContent() && !app(ModerationGate::class)->suspended($author);
    }

    /**
     * @return bool
     */
    public function isBlockade(): bool
    {
        return $this->blockade;
    }
}
