<?php

namespace App\Http\Livewire\Frontend;

use App\Domains\Social\Models\Cards;
use App\Http\Livewire\DataTable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Class SocialCardsTable.
 */
class SocialCardsTable extends DataTable
{
    protected string $defaultSortColumn = 'id';

    protected string $defaultSortDirection = 'desc';

    protected function columns(): array
    {
        return [
            [__('ID'), 'id'],
            [__('Picture')],
            [__('Content'), 'content'],
            [__('Created At'), 'created_at'],
            [__('Updated At'), 'updated_at'],
        ];
    }

    protected function query(): Builder
    {
        return Cards::active(true)
            ->blockade(false)
            ->when($this->getFilter('search'), fn ($query, $term) => $query->search($term));
    }

    protected function rowView(): string
    {
        return 'frontend.social.cards.includes.row';
    }
}
