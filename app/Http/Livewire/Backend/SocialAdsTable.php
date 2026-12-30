<?php

namespace App\Http\Livewire\Backend;

use App\Domains\Social\Models\Ads;
use App\Http\Livewire\DataTable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Class SocialAdsTable.
 */
class SocialAdsTable extends DataTable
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
            $query = Ads::onlyTrashed();
        } else if ($this->status === 'deactivated') {
            $query = Ads::where('active', false);
        } else {
            $query = Ads::where('active', true);
        }

        return $query
            ->when($this->getFilter('search'), fn ($query, $term) => $query->search($term))
            ->when($this->getFilter('type'), fn ($query, $type) => $query->where('type', $type))
            ->when($this->getFilter('render'), fn ($query, $value) => $query->where('render', $value === 'yes'))
            ->when($this->getFilter('payment'), fn ($query, $value) => $query->where('payment', $value === 'yes'))
            ->when($this->getFilter('active'), fn ($query, $active) => $query->where('active', $active === 'yes'));
    }

    protected function filters(): array
    {
        return [
            'type' => [__('Type'), [
                    '' => 'Any',
                    Ads::TYPE_ALL => __('Draw All'),
                    Ads::TYPE_BANNER => __('Draw Banner'),
                    Ads::TYPE_CONTENT => __('Draw Content'),
                ]],
            'active' => [__('Active'), [
                    '' => __('Any'),
                    'yes' => __('Yes'),
                    'no' => __('No'),
                ]],
            'render' => [__('Render'), [
                    '' => __('Any'),
                    'yes' => __('Rainbow'),
                    'no' => __('Grayscale'),
                ]],
            'payment' => [__('Payment Status'), [
                    '' => __('Any'),
                    'yes' => __('Yes'),
                    'no' => __('No'),
                ]],
        ];
    }

    protected function columns(): array
    {
        return [
            [__('Type'), 'type'],
            [__('Name'), 'name'],
            [__('Probability'), 'probability'],
            [__('Active'), 'active'],
            [__('Render'), 'render'],
            [__('Payment Status'), 'payment'],
            [__('Starts At'), 'starts_at'],
            [__('Ends At'), 'ends_at'],
            [__('Actions')],
        ];
    }

    protected function rowView(): string
    {
        return 'backend.social.ads.includes.row';
    }
}
