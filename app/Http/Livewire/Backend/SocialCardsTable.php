<?php

namespace App\Http\Livewire\Backend;

use App\Domains\Auth\Models\User;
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

    #[\Livewire\Attributes\Locked]
    public $status;

    public function mount($status = 'active'): void
    {
        $this->status = $status;
    }

    protected function query(): Builder
    {
        if ($this->status === 'deleted') {
            $query = Cards::onlyTrashed();
        } else if ($this->status === 'deactivated') {
            $query = Cards::where('active', false);
        } else {
            $query = Cards::where('active', true);
        }

        return $query
            ->when($this->getFilter('search'), fn ($query, $term) => $query->search($term))
            ->when($this->getFilter('active'), fn ($query, $active) => $query->where('active', $active === 'yes'))
            ->when($this->getFilter('blockade'), fn ($query, $blockade) => $query->where('blockade', $blockade === 'yes'));
    }

    protected function orderRows(Builder $query, string $field, string $direction): void
    {
        if ($field === 'author') {
            $query->orderBy(User::select('name')
                ->whereColumn('users.id', $query->qualifyColumn('model_id'))
                ->where($query->qualifyColumn('model_type'), User::class), $direction);

            return;
        }

        parent::orderRows($query, $field, $direction);
    }

    protected function columns(): array
    {
        return [
            [__('ID'), 'id'],
            [__('Author'), 'author'],
            [__('Picture'), 'picture'],
            [__('Content'), 'content'],
            [__('Platform')],
            [__('Created At'), 'created_at'],
            [__('Actions')],
        ];
    }

    protected function rowView(): string
    {
        return 'backend.social.cards.includes.row';
    }
}
