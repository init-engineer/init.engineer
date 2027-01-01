<select name="reason" aria-label="處置理由" class="form-control w-auto mr-2 my-1" required>
    <option value="">請選擇理由</option>
    @foreach (\App\Domains\Social\Models\ModerationCase::REASONS as $code => $label)
        <option value="{{ $code }}">{{ $label }}</option>
    @endforeach
</select>
