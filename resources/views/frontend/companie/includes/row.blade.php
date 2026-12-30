<td>
    @if($row->getLogo() !== null)
        <img src="{{ $row->getLogo() }}" alt="{{ $row->name }}" class="rounded" style="width: 24px; heigth: 24px;">
    @else
        <img src="/img/default/512x512.png" alt="Default Logo" class="rounded" style="width: 24px; heigth: 24px;">
    @endif
</td>

<td>
    <p>{{ $row->name }}</p>
</td>

<td>
    <p>{{ $row->area }}</p>
</td>

<td>
    <p style="width: 320px; max-width: 320px;">{{ Str::limit($row->description, 191, '...') }}</p>
</td>

<td>
    @include('frontend.companie.includes.actions', ['companie' => $row])
</td>
