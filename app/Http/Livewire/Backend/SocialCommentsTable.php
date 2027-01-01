<?php

namespace App\Http\Livewire\Backend;

use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Comments;
use App\Domains\Social\Models\Platform;
use App\Domains\Social\Services\Moderation\ModerationGate;
use App\Http\Livewire\DataTable;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;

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

    #[Computed]
    public function showPlatform(): bool
    {
        $user = auth()->user();

        return $user?->isAdmin() && $user->canAny(Platform::LIST_PERMISSIONS);
    }

    protected function query(): Builder
    {
        if (isset($this->cards)) {
            abort_unless(auth()->user()?->can('admin.social.cards.list'), 403);
        }

        if ($this->status === 'deleted') {
            $query = Comments::onlyTrashed();
        } elseif ($this->status === 'deactivated') {
            $query = Comments::where('active', false);
        } else {
            $query = Comments::where('active', true);
        }

        if (isset($this->cards)) {
            $query->where('card_id', $this->cards->id);
        }
        if ($this->showPlatform) {
            $query->with(['platform' => function ($platform) {
                $platform->select('id', 'name', 'type');
                if (isset($this->cards)) {
                    $platform->linkedToCard($this->cards->id);
                }
            }]);
        }

        return ModerationGate::unrestricted($query)
            ->when($this->getFilter('search'), fn ($query, $term) => $query->search($term))
            ->when($this->getFilter('active'), fn ($query, $active) => $query->where('active', $active === 'yes'))
            ->when($this->getFilter('blockade'), fn ($query, $blockade) => $query->where('blockade', $blockade === 'yes'));
    }

    protected function columns(): array
    {
        return [
            [__('ID'), 'id'],
            ...($this->showPlatform ? [[__('Platform'), 'platform_id']] : []),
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
