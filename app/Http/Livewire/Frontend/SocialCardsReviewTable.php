<?php

namespace App\Http\Livewire\Frontend;

use App\Domains\Social\Models\Cards;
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
        return Cards::whereDate('created_at', '>=', Carbon::now()->subDays(14))
            ->active(false)
            ->blockade(false)
            ->when($this->getFilter('search'), fn ($query, $term) => $query->search($term));
    }

    protected function rowView(): string
    {
        return 'frontend.social.cards.includes.review';
    }
}
