<?php

namespace App\Http\Livewire\Backend;

use App\Domains\Auth\Models\Role;
use App\Http\Livewire\DataTable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Class RolesTable.
 */
class RolesTable extends DataTable
{
    protected function query(): Builder
    {
        return Role::with('permissions:id,name,description')
            ->withCount('users')
            ->when($this->getFilter('search'), fn ($query, $term) => $query->search($term));
    }

    protected function columns(): array
    {
        return [
            [__('Type'), 'type'],
            [__('Name'), 'name'],
            [__('Permissions')],
            [__('Number of Users'), 'users_count'],
            [__('Actions')],
        ];
    }

    protected function rowView(): string
    {
        return 'backend.auth.role.includes.row';
    }
}
