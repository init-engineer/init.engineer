<td>
    {{ $row->name }}
</td>

<td>
    <img src="{{ asset('img/icon/' . $row->type . '.png') }}" class="img-fluid" style="width: 32px;" alt="{{ ucfirst($row->type) }}" />
</td>

<td>
    {{ $row->action }}
</td>

<td>
    @include('backend.social.platform.includes.active', ['platform' => $row])
</td>

@if ($this->cards === null)
    <td>
        @include('backend.social.platform.includes.actions', ['platform' => $row])
    </td>
@endif
