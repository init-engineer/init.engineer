<?php

namespace App\Http\Livewire\Backend;

use App\Domains\Auth\Models\User;
use App\Http\Livewire\DataTable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Class UsersTable.
 */
class UsersTable extends DataTable
{
    #[\Livewire\Attributes\Locked]
    public $status;

    public function mount($status = 'active'): void
    {
        $this->status = $status;
    }

    protected function query(): Builder
    {
        $query = User::with('roles', 'twoFactorAuth')->withCount('twoFactorAuth');

        if ($this->status === 'deleted') {
            $query = $query->onlyTrashed();
        } elseif ($this->status === 'deactivated') {
            $query = $query->onlyDeactivated();
        } else {
            $query = $query->onlyActive();
        }

        return $query
            ->when($this->getFilter('search'), fn ($query, $term) => $query->search($term))
            ->when($this->getFilter('type'), fn ($query, $type) => $query->where('type', $type))
            ->when($this->getFilter('active'), fn ($query, $active) => $query->where('active', $active === 'yes'))
            ->when($this->getFilter('verified'), fn ($query, $verified) => $verified === 'yes' ? $query->whereNotNull('email_verified_at') : $query->whereNull('email_verified_at'));
    }

    protected function filters(): array
    {
        return [
            'type' => ['User Type', [
                    '' => 'Any',
                    User::TYPE_ADMIN => 'Administrators',
                    User::TYPE_USER => 'Users',
                ]],
            'active' => ['Active', [
                    '' => 'Any',
                    'yes' => 'Yes',
                    'no' => 'No',
                ]],
            'verified' => ['E-mail Verified', [
                    '' => 'Any',
                    'yes' => 'Yes',
                    'no' => 'No',
                ]],
        ];
    }

    protected function columns(): array
    {
        return [
            [__('Type'), 'type'],
            [__('Name'), 'name'],
            [__('E-mail'), 'email'],
            [__('Verified'), 'email_verified_at'],
            [__('2FA'), 'two_factor_auth_count'],
            [__('Roles')],
            [__('Additional Permissions')],
            [__('Actions')],
        ];
    }

    protected function rowView(): string
    {
        return 'backend.auth.user.includes.row';
    }
}
