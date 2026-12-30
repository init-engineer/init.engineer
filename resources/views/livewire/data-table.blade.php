<div>
    <div class="d-flex flex-wrap align-items-center mb-2">
        <input type="search" class="form-control w-auto mr-2 mb-2" maxlength="255"
               wire:model.live.debounce.350ms="search" placeholder="@lang('Search')" aria-label="@lang('Search')">
        @foreach ($filters as $key => [$label, $options])
            <label class="mr-2 mb-2">{{ __($label) }}
                <select class="custom-select w-auto" wire:model.live="selected.{{ $key }}">
                    @foreach ($options as $value => $option)
                        <option value="{{ $value }}">{{ __($option) }}</option>
                    @endforeach
                </select>
            </label>
        @endforeach
        <select class="custom-select w-auto ml-auto mb-2" wire:model.live="perPage" aria-label="@lang('Per Page')">
            @foreach ($sizes as $size)
                <option value="{{ $size }}">{{ $size }}</option>
            @endforeach
        </select>
    </div>
    <div class="table-responsive">
        <table class="table table-striped">
            <thead>
                <tr>
                    @foreach ($columns as $column)
                        @if (isset($column[1]))
                            <th scope="col" aria-sort="{{ $sortField === $column[1] ? ($sortDirection === 'asc' ? 'ascending' : 'descending') : 'none' }}">
                                <button type="button" class="btn btn-link p-0 text-nowrap" wire:click="sortBy('{{ $column[1] }}')">
                                    {{ $column[0] }} {{ $sortField === $column[1] ? ($sortDirection === 'asc' ? '↑' : '↓') : '' }}
                                </button>
                            </th>
                        @else
                            <th scope="col">{{ $column[0] }}</th>
                        @endif
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr wire:key="{{ $this->getId() }}-row-{{ $row->getKey() }}">
                        @include($rowView)
                    </tr>
                @empty
                    <tr><td colspan="{{ count($columns) }}" class="text-center">@lang('No results found.')</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $rows->links() }}
</div>
