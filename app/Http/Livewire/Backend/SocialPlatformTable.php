<?php

namespace App\Http\Livewire\Backend;

use App\Domains\Social\Models\Platform;
use App\Http\Livewire\DataTable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Class SocialPlatformTable.
 */
class SocialPlatformTable extends DataTable
{
    #[\Livewire\Attributes\Locked]
    public $status;

    public function mount($status = 'active'): void
    {
        $this->status = $status;
    }

    protected function query(): Builder
    {
        if ($this->status === 'deleted') {
            $query = Platform::onlyTrashed();
        } else if ($this->status === 'deactivated') {
            $query = Platform::where('active', false);
        } else {
            $query = Platform::where('active', true);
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
            [__('Actions')],
        ];
    }

    protected function rowView(): string
    {
        return 'backend.social.platform.includes.row';
    }
}
