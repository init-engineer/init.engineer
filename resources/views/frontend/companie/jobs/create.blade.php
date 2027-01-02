@extends('frontend.layouts.app')

@section('title', '新增職缺')

@section('content')
    <div class="container py-3 text-break" style="min-width: 0">
        <h1 class="h3">{{ $companie->name }} · 新增職缺</h1>
        <p>此職缺僅儲存為草稿，公開刊登尚未開放。</p>
        <form method="post" action="{{ route('api.jobs.store') }}">
            @csrf
            <input type="hidden" name="companie_id" value="{{ $companie->id }}">
            <label for="name">職缺名稱（必填）</label>
            <input class="form-control mb-3" id="name" name="name" value="{{ old('name') }}" maxlength="191" required>
            <label for="type">職缺類型（必填）</label>
            <select class="form-control mb-3" id="type" name="type" required>
                @foreach($types as $value => $label)
                    <option value="{{ $value }}" @selected(old('type') === $value)>{{ $label }}</option>
                @endforeach
            </select>
            @foreach(['scope' => '工作範疇（必填）', 'require' => '工作需求', 'remote' => '遠端工作'] as $key => $label)
                <label for="{{ $key }}">{{ $label }}</label>
                <textarea class="form-control mb-3" id="{{ $key }}" name="content[{{ $key }}]" @required($key === 'scope')>{{ old('content.'.$key) }}</textarea>
            @endforeach
            <label for="pay-type">支薪方式</label>
            <input class="form-control mb-3" id="pay-type" name="pay[type]" value="{{ old('pay.type') }}">
            @foreach(['min' => '最低薪資', 'max' => '最高薪資'] as $key => $label)
                <label for="{{ $key }}">{{ $label }}</label>
                <input class="form-control mb-3" type="number" min="0" step="any" id="{{ $key }}" name="pay[amount][{{ $key }}]" value="{{ old('pay.amount.'.$key) }}">
            @endforeach
            <button class="btn btn-dos" type="submit">儲存草稿</button>
            <a class="btn btn-link" href="{{ route('frontend.companie.jobs.index', $companie->uuid) }}">取消</a>
        </form>
    </div>
@endsection
