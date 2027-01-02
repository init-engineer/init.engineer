<?php

namespace App\Http\Livewire\Frontend;

use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Reviews;
use Carbon\Carbon;
use App\Http\Livewire\DataTable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Class SocialCardsReviewTable.
 */
class SocialCardsReviewTable extends DataTable
{
    protected string $defaultSortColumn = 'created_at';

    protected string $defaultSortDirection = 'desc';

    protected function columns(): array
    {
        return [
            [__('ID'), 'id'],
            [__('Picture')],
            [__('Content'), 'content'],
            [__('Vote')],
            [__('Created At'), 'created_at'],
        ];
    }

    protected function query(): Builder
    {
        // Hydrate the page together. A status request per row exhausts the shared API limit.
        return Cards::whereDate('created_at', '>=', Carbon::now()->subDays(14))
            ->addSelect(['my_point' => Reviews::select('point')
                ->whereColumn('card_id', 'social_cards.id')
                ->where('model_id', auth()->id())->limit(1)])
            ->withCount([
                'reviews as yes_count' => fn ($query) => $query->where('point', '>', 0),
                'reviews as no_count' => fn ($query) => $query->where('point', '<', 0),
            ])
            ->active(false)
            ->blockade(false)
            ->tap($this->applySearch(...));
    }

    protected function rowView(): string
    {
        return 'frontend.social.cards.includes.review';
    }
}
