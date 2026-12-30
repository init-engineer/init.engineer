<?php

namespace App\Http\Livewire\Backend;

use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Platform;
use App\Http\Livewire\DataTable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Class SocialPlatformCardsTable.
 */
class SocialPlatformCardsTable extends DataTable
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
            return Platform::onlyTrashed();
        }

        if ($this->status === 'deactivated') {
            return Platform::where('active', false);
        }

        return Platform::where('active', true);
    }

    protected function columns(): array
    {
        return [
            [__('Name'), 'name'],
            [__('Type'), 'type'],
            [__('Active')],
            [__('Actions')],
        ];
    }

    protected function rowView(): string
    {
        return 'backend.social.platform.cards.includes.row';
    }
}
