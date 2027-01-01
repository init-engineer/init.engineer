@extends('backend.layouts.app')
@section('title', '廣告與檢舉複核')
@section('content')
    @include('backend.social.moderation.nav')
    <x-backend.card>
        <x-slot name="header">廣告與檢舉複核</x-slot>
        <x-slot name="body">
            <p class="text-muted">申訴優先，其次按檢舉人數排列。檢舉不會自動隱藏內容。</p>
            @foreach ($cases as $case)
                <div class="border-top py-3 d-flex flex-wrap align-items-center justify-content-between">
                    <div class="mr-3">
                        <a class="h5" href="{{ route('admin.social.moderation.show', $case) }}">{{ $case::TYPES[$case->kind] }} #{{ $case->target_id }}</a>
                        <span class="badge badge-light">{{ $case::STATES[$case->state] }}</span>
                        @if ($case->appeal)<span class="badge badge-warning">有申訴</span>@endif
                        <div class="mt-1">
                            {{ $case->reports }} 人檢舉
                            @foreach ($reasons->get($case->id, []) as $report)
                                <span class="badge badge-info">{{ $case::REPORTS[$report->reason] }}</span>
                            @endforeach
                            @foreach ($case->signals['reasons'] ?? [] as $signal)
                                <span class="badge badge-warning">{{ \App\Domains\Social\Services\Moderation\ModerationGate::SIGNALS[$signal] }}</span>
                            @endforeach
                        </div>
                    </div>
                    <div class="mt-1">
                        <small class="text-muted mr-2">{{ $case->updated_at->format('Y-m-d H:i') }}</small>
                        <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.social.moderation.show', $case) }}">查看案件</a>
                    </div>
                </div>
            @endforeach
            @if ($cases->isEmpty())<p class="mb-0">目前沒有案件。</p>@endif
            {{ $cases->links() }}
        </x-slot>
    </x-backend.card>
@endsection
