<?php

namespace App\Http\Livewire;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

abstract class DataTable extends Component
{
    use WithPagination;

    public string $search = '';
    public array $selected = [];
    public int $perPage = 10;

    #[Locked]
    public string $sort = '';

    #[Locked]
    public string $direction = 'asc';

    protected string $defaultSortColumn = 'id';
    protected string $defaultSortDirection = 'asc';

    abstract protected function query(): Builder;

    /** Each column is [heading, optional sortable field]. */
    abstract protected function columns(): array;

    abstract protected function rowView(): string;

    protected function filters(): array
    {
        return [];
    }

    protected function getFilter(string $key): ?string
    {
        if ($key === 'search') {
            return mb_substr(trim($this->search), 0, 255);
        }

        $value = $this->selected[$key] ?? null;

        return is_string($value) && isset($this->filters()[$key][1][$value]) ? $value : null;
    }

    protected function applySearch(Builder $query): void
    {
        $term = $this->getFilter('search');
        if ($term !== '') {
            $query->search($term);
        }
    }

    public function updated($name): void
    {
        if (in_array(explode('.', $name)[0], ['search', 'selected', 'perPage'], true)) {
            $this->resetPage();
        }
    }

    public function sortBy(string $field): void
    {
        abort_unless(in_array($field, array_column($this->columns(), 1), true), 422);

        $this->direction = ($this->sort ?: $this->defaultSortColumn) === $field
            && ($this->sort ? $this->direction : $this->defaultSortDirection) === 'asc' ? 'desc' : 'asc';
        $this->sort = $field;
        $this->resetPage();
    }

    protected function orderRows(Builder $query, string $field, string $direction): void
    {
        $query->orderBy($field, $direction);
    }

    public function render(): View
    {
        $query = $this->query();
        $field = $this->sort ?: $this->defaultSortColumn;
        $direction = $this->sort ? $this->direction : $this->defaultSortDirection;
        $this->orderRows($query, $field, $direction);
        $sizes = [10, 25, 50, 100];

        return view('livewire.data-table', [
            'rows' => $query->paginate(in_array($this->perPage, $sizes, true) ? $this->perPage : 10),
            'columns' => $this->columns(),
            'filters' => $this->filters(),
            'rowView' => $this->rowView(),
            'sizes' => $sizes,
            'sortField' => $field,
            'sortDirection' => $direction,
        ]);
    }
}
