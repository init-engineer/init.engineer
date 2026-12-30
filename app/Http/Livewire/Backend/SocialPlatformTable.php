<?php

namespace App\Http\Livewire\Backend;

use App\Domains\Social\Models\Platform;
use App\Http\Livewire\DataTable;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;

/**
 * Class SocialPlatformTable.
 */
class SocialPlatformTable extends DataTable
{
    #[Locked]
    public $status;

    #[Locked]
    public ?int $cards = null;

    public function mount($status = 'active', ?int $cards = null): void
    {
        $this->status = $status;
        $this->cards = $cards;
    }

    protected function query(): Builder
    {
        $user = auth()->user();
        abort_unless($user?->isAdmin(), 403);

        if ($this->cards !== null) {
            abort_unless($user->can('admin.social.cards.list') && $user->canAny(Platform::LIST_PERMISSIONS), 403);

            $query = Platform::linkedToCard($this->cards);
        } elseif ($this->status === 'deleted') {
            abort_unless($user->hasRole(config('boilerplate.access.role.social_admin')), 403);
            $query = Platform::onlyTrashed();
        } elseif ($this->status === 'deactivated') {
            abort_unless($user->can('admin.social.platform.reactivate'), 403);
            $query = Platform::where('active', false);
        } else {
            abort_unless($user->canAny(Platform::LIST_PERMISSIONS), 403);
            $query = Platform::active();
        }

        return $query
            ->when($this->getFilter('search'), fn ($query, $term) => $query->search($term))
            ->when($this->getFilter('type'), fn ($query, $type) => $query->where('type', $type))
            ->when($this->getFilter('action'), fn ($query, $value) => $query->where('action', $value))
            ->when($this->getFilter('active'), fn ($query, $active) => $query->where('active', $active === 'yes'));
    }

    protected function filters(): array
    {
        return [
            'type' => ['Type', [
                    '' => 'Any',
                    Platform::TYPE_LOCAL => 'Local',
                    Platform::TYPE_DISCORD => 'Discord',
                    Platform::TYPE_FACEBOOK => 'Facebook',
                    Platform::TYPE_PLURK => 'Plurk',
                    Platform::TYPE_TELEGRAM => 'Telegram',
                    Platform::TYPE_TUMBLR => 'Tumblr',
                    Platform::TYPE_TWITTER => 'Twitter',
                ]],
            'action' => ['Action', [
                    '' => 'Any',
                    Platform::ACTION_INACTION => 'Inaction',
                    Platform::ACTION_PUBLISH => 'Publish',
                    Platform::ACTION_NOTIFICATION => 'Notification',
                ]],
            'active' => ['Active', [
                    '' => 'Any',
                    'yes' => 'Yes',
                    'no' => 'No',
                ]],
        ];
    }

    protected function columns(): array
    {
        return [
            [__('Name'), 'name'],
            [__('Type'), 'type'],
            [__('Action'), 'action'],
            [__('Active'), 'active'],
            ...($this->cards === null ? [[__('Actions')]] : []),
        ];
    }

    protected function rowView(): string
    {
        return 'backend.social.platform.includes.row';
    }
}
