<?php

namespace App\Domains\Social\Models\Traits\Scope;

use App\Domains\Social\Models\PlatformCards;
use Illuminate\Database\Eloquent\Builder;

/**
 * Trait PlatformScope.
 */
trait PlatformScope
{
    public function scopeLinkedToCard(Builder $query, int $cardId): Builder
    {
        return $query->active()->whereIn('id', PlatformCards::query()
            ->select('platform_id')
            ->where('card_id', $cardId)
            ->where('active', true)
            ->whereHas('card'));
    }

    /**
     * @param $query
     * @param $term
     *
     * @return mixed
     */
    public function scopeSearch($query, $term)
    {
        return $query->where(function ($query) use ($term) {
            $query->where('name', 'like', '%' . $term . '%');
        });
    }

    /**
     * @param      $query
     * @param bool $status
     *
     * @return mixed
     */
    public function scopeActive($query, $status = true)
    {
        return $query->where('active', $status);
    }

    /**
     * @param $query
     *
     * @return mixed
     */
    public function scopeOnlyActive($query)
    {
        return $query->whereActive(true);
    }

    /**
     * @param $query
     *
     * @return mixed
     */
    public function scopeOnlyDeactivated($query)
    {
        return $query->whereActive(false);
    }
}
