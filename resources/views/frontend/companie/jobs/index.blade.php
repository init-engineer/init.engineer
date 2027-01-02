@extends('frontend.layouts.app')

@section('title', '管理職缺')

@section('content')
    <div class="container py-3 text-break" style="min-width: 0">
        <h1 class="h3">{{ $companie->name }} · 管理職缺</h1>
        <p>公開刊登尚未開放。</p>
        <a class="btn btn-dos mb-3" href="{{ route('frontend.companie.show', $companie->uuid) }}">返回公司</a>
        @if($companie->active && !$companie->blockade)
            <a class="btn btn-dos mb-3" href="{{ route('frontend.companie.jobs.create', $companie->uuid) }}">新增職缺</a>
        @else
            <p>公司已停用或遭封鎖，無法新增職缺。</p>
        @endif

        @forelse($jobs as $job)
            <article class="card mb-3">
                <div class="card-body">
                    <h2 class="h4">{{ $job->name }}</h2>
                    <p>{{ $job::TYPES[$job->type] ?? $job->type }} · {{ $job->blockade ? '已封鎖' : ($job->closure ? '已關閉' : ($job->publish ? '已發佈' : '草稿')) }}</p>
                    <p style="white-space: pre-line">{{ $job->content['scope'] ?? '' }}</p>
                    @foreach(['require' => '工作需求', 'remote' => '遠端工作'] as $key => $label)
                        @if(isset($job->content[$key]))
                            <p>{{ $label }}　{{ $job->content[$key] }}</p>
                        @endif
                    @endforeach
                    @if(isset($job->pay['type']) || isset($job->pay['amount']['min']) || isset($job->pay['amount']['max']))
                        <p>薪資　{{ $job->pay['type'] ?? '' }} {{ $job->pay['amount']['min'] ?? '未填' }} ～ {{ $job->pay['amount']['max'] ?? '未填' }}</p>
                    @endif
                </div>
            </article>
        @empty
            <p>尚無職缺。</p>
        @endforelse
        {{ $jobs->links() }}
    </div>
@endsection
