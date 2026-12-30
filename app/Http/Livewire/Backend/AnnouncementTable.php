<?php

namespace App\Http\Livewire\Backend;

use App\Domains\Announcement\Models\Announcement;
use App\Http\Livewire\DataTable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Class AnnouncementTable.
 */
class AnnouncementTable extends DataTable
{
    #[\Livewire\Attributes\Locked]
    public $status;

    public function mount($status = 'enabled'): void
    {
        $this->status = $status;
    }

    protected function query(): Builder
    {
        if ($this->status === 'deleted') {
            $query = Announcement::onlyTrashed();
        } else if ($this->status === 'deactivated') {
            $query = Announcement::where('enabled', false);
        } else {
            $query = Announcement::where('enabled', true);
        }

        return $query
            ->when($this->getFilter('search'), fn ($query, $term) => $query->search($term))
            ->when($this->getFilter('type'), fn ($query, $type) => $query->where('area', $type))
            ->when($this->getFilter('enabled'), fn ($query, $active) => $query->where('enabled', $active === 'yes'));
    }

    protected function filters(): array
    {
        return [
            'type' => [__('Area'), [
                    '' => __('Any'),
                    Announcement::AREA_BACKEND => __('Backend'),
                    Announcement::AREA_FRONTEND => __('Frontend'),
                ]],
            'enabled' => [__('Enabled Status'), [
                    '' => __('Any'),
                    'yes' => __('Enabled'),
                    'no' => __('Disabled'),
                ]],
        ];
    }

    protected function columns(): array
    {
        return [
            [__('Message'), 'message'],
            [__('Area'), 'area'],
            [__('Enabled Status'), 'enabled'],
            [__('Starts At'), 'starts_at'],
            [__('Ends At'), 'ends_at'],
            [__('Actions')],
        ];
    }

    protected function rowView(): string
    {
        return 'backend.announcement.includes.row';
    }
}
