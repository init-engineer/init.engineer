<ul>
    @forelse ($cards->platformCards->pluck('platform')->filter() as $platform)
        <li>[{{ $platform->type }} - {{ $platform->action }}] {{ $platform->name }}</li>
    @empty
        <li>沒有</li>
    @endforelse
</ul>
