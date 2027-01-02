<?php

namespace App\Http\Livewire\Frontend;

use App\Domains\Auth\Models\User;
use App\Domains\Companie\Models\Companies;
use App\Http\Livewire\DataTable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Class CompanieSelfTable.
 */
class CompanieSelfTable extends DataTable
{
    protected string $defaultSortColumn = 'id';

    protected string $defaultSortDirection = 'desc';

    protected function columns(): array
    {
        return [
            [__('Logo')],
            [__('Name'), 'name'],
            [__('Area'), 'area'],
            [__('Description'), 'description'],
            [__('Actions')],
        ];
    }

    protected function query(): Builder
    {
        abort_unless(auth()->check(), 403);

        return Companies::where('model_type', User::class)
            ->where('model_id', auth()->id())
            ->when(($term = $this->getFilter('search')) !== '', fn ($query) => $query->where('name', 'like', '%'.$term.'%'));
    }

    protected function rowView(): string
    {
        return 'frontend.companie.includes.row';
    }
}
