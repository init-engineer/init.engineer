<form method="post" action="{{ route('admin.social.moderation.classify') }}" class="d-flex flex-wrap align-items-center" autocomplete="off">
    @csrf
    @if (isset($hash))
        <input type="hidden" name="kind" value="{{ $kind }}">
        <input type="hidden" name="digest" value="{{ $hash }}">
        <strong class="mr-3">{{ \App\Domains\Social\Services\Moderation\SourceRules::KINDS[$kind] }} · {{ substr($hash, 0, 12) }}</strong>
    @else
        <select class="form-control w-auto mr-2 my-1" name="kind" aria-label="來源類型">
            @foreach (\App\Domains\Social\Services\Moderation\SourceRules::KINDS as $code => $label)
                <option value="{{ $code }}">{{ $label }}</option>
            @endforeach
        </select>
        <input class="form-control w-auto mr-2 my-1" type="text" name="value" maxlength="2048" required placeholder="輸入來源" aria-label="來源">
    @endif
    <select class="form-control w-auto mr-2 my-1" name="classification" aria-label="來源分類" required>
        @foreach (\App\Domains\Social\Services\Moderation\SourceRules::CLASSES as $code => $label)
            <option value="{{ $code }}" @selected(($classification ?? 'unknown') === $code)>{{ $label }}</option>
        @endforeach
    </select>
    @include('backend.social.moderation.reason')
    <button class="btn btn-outline-primary my-1">儲存分類</button>
</form>
