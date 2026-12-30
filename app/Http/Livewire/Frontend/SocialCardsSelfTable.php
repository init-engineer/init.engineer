<?php

namespace App\Http\Livewire\Frontend;

use App\Domains\Auth\Models\User;
use App\Domains\Social\Models\Cards;
use App\Http\Livewire\DataTable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Class SocialCardsSelfTable.
 */
class SocialCardsSelfTable extends DataTable
{
    protected string $defaultSortColumn = 'id';

    protected string $defaultSortDirection = 'desc';

    protected function filters(): array
    {
        return [
            'active' => ['Active', [
                    '' => 'Any',
                    'yes' => 'Yes',
                    'no' => 'No',
                ]],
            'blockade' => ['Blockade', [
                    '' => 'Any',
                    'yes' => 'Yes',
                    'no' => 'No',
                ]],
        ];
    }

    protected function columns(): array
    {
        return [
            [__('ID'), 'id'],
            [__('Picture')],
            [__('Content'), 'content'],
            [__('Active Status'), 'active'],
            [__('Blockade Status'), 'blockade'],
            [__('Created At'), 'created_at'],
            [__('Updated At'), 'updated_at'],
        ];
    }

    protected function query(): Builder
    {
        abort_unless(auth()->check(), 403);

        return Cards::where('model_type', User::class)
            ->where('model_id', auth()->id())
            ->when($this->getFilter('search'), fn ($query, $term) => $query->search($term))
            ->when($this->getFilter('active'), fn ($query, $active) => $query->where('active', $active === 'yes'))
            ->when($this->getFilter('blockade'), fn ($query, $blockade) => $query->where('blockade', $blockade === 'yes'));
    }

    protected function rowView(): string
    {
        return 'frontend.social.cards.includes.self';
    }
}
