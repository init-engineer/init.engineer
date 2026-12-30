<?php

namespace App\Http\Livewire\Backend;

use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Comments;
use App\Http\Livewire\DataTable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Class SocialCommentsTable.
 */
class SocialCommentsTable extends DataTable
{
    #[\Livewire\Attributes\Locked]
    public $status;

    #[\Livewire\Attributes\Locked]
    public $cards;

    public function mount($status = 'active', $cards = null): void
    {
        $this->status = $status;

        if (isset($cards)) {
            $this->cards = Cards::findOrFail($cards);
        }
    }

    protected function query(): Builder
    {
        if ($this->status === 'deleted') {
            $query = Comments::onlyTrashed();
            if (isset($this->cards)) {
                $query->where('card_id', $this->cards->id);
            }
        } else if ($this->status === 'deactivated') {
            $query = Comments::where('active', false);
            if (isset($this->cards)) {
                $query->where('card_id', $this->cards->id);
            }
        } else {
            $query = Comments::where('active', true);
            if (isset($this->cards)) {
                $query->where('card_id', $this->cards->id);
            }
        }

        return $query
            ->when($this->getFilter('search'), fn ($query, $term) => $query->search($term))
            ->when($this->getFilter('active'), fn ($query, $active) => $query->where('active', $active === 'yes'))
            ->when($this->getFilter('blockade'), fn ($query, $blockade) => $query->where('blockade', $blockade === 'yes'));
    }

    protected function columns(): array
    {
        return [
            [__('ID'), 'id'],
            [__('Platform'), 'platform_id'],
            [__('Author'), 'user_name'],
            [__('Content'), 'content'],
            ...(\Illuminate\Support\Facades\Route::has('admin.social.comments.destroy') ? [[__('Actions')]] : []),
        ];
    }

    protected function rowView(): string
    {
        return 'backend.social.comments.includes.row';
    }
}
