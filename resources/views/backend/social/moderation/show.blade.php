@extends('backend.layouts.app')
@section('title', '案件複核')
@section('content')
    @include('backend.social.moderation.nav')
    <x-backend.card>
        <x-slot name="header">
            案件 #{{ $case->id }} · {{ $case::TYPES[$case->kind] }} #{{ $case->target_id }}
            <span class="badge badge-light">{{ $case::STATES[$case->state] }}</span>
        </x-slot>
        <x-slot name="body">
            <div class="mb-3">
                @foreach ($reports as $report)
                    <span class="badge badge-info">{{ $case::REPORTS[$report->reason] }} · {{ $report->total }} 人</span>
                @endforeach
                @foreach ($case->signals['reasons'] ?? [] as $signal)
                    <span class="badge badge-warning">{{ \App\Domains\Social\Services\Moderation\ModerationGate::SIGNALS[$signal] }}</span>
                @endforeach
            </div>
            @if ($context)
                <p class="text-break">所屬文章 #{{ $context->id }} · {{ \App\Domains\Social\Services\Moderation\SourceRules::excerpt($context->content) }}</p>
            @endif
            @if ($parent)
                <p class="text-break">上層留言 #{{ $parent->id }} · {{ \App\Domains\Social\Services\Moderation\SourceRules::excerpt($parent->content) }}</p>
            @endif
            @if ($preview->isEmpty())
                <p>原內容已刪除，僅保留案件紀錄。</p>
            @else
                <h5>同批預覽</h5>
                <p class="text-muted">第一筆為本案，另列同一本站帳號近七天的文章與留言各最多十則。只處置勾選項目，核准後仍須遵守原群審規則。</p>
                <form method="post" action="{{ route('admin.social.moderation.decide', $case) }}">
                    @csrf
                    @foreach ($preview as $row)
                        <div class="d-flex border-top py-3">
                            <input id="row-{{ $loop->index }}" type="checkbox" class="d-block align-self-start mt-1 mr-3" name="selected[]" value="{{ $row['token'] }}" @disabled(!$row['token'])>
                            <label for="row-{{ $loop->index }}" class="d-block text-break mb-0">
                                <strong>{{ $row['label'] }}</strong>
                                <b class="badge badge-secondary">{{ $row['state'] }}</b>
                                @if (!$row['active'])<b class="badge badge-light">未啟用</b>@endif
                                <small class="text-muted ml-1">{{ $row['time']?->format('Y-m-d H:i') }}</small>
                                <br>{{ $row['text'] }}
                            </label>
                            @if ($row['case_id'] && $row['case_id'] !== $case->id)
                                <a class="ml-auto pl-2 text-nowrap" href="{{ route('admin.social.moderation.show', $row['case_id']) }}">案件 #{{ $row['case_id'] }}</a>
                            @endif
                        </div>
                    @endforeach
                    @if ($preview->contains('token', '!=', null))
                        <div class="d-flex flex-wrap align-items-center border-top pt-3">
                            <select name="decision" aria-label="處置方式" class="form-control w-auto mr-2 my-1" required>
                                <option value="">請選擇處置方式</option>
                                @foreach ($case::ACTIONS as $code => $label)
                                    <option value="{{ $code }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            @include('backend.social.moderation.reason')
                            <button class="btn btn-primary my-1">套用至勾選項目</button>
                        </div>
                    @endif
                </form>
            @endif
        </x-slot>
    </x-backend.card>
    @if ($sources)
        <x-backend.card>
            <x-slot name="header">本案來源</x-slot>
            <x-slot name="body">
                @foreach ($sources as $hash => $source)
                    @include('backend.social.moderation.classify', $source)
                @endforeach
            </x-slot>
        </x-backend.card>
    @endif
    <x-backend.card>
        <x-slot name="header">處置與申訴紀錄</x-slot>
        <x-slot name="body">
            @forelse ($actions as $action)
                <div class="border-top py-2">
                    <strong>{{ $case::ACTIONS[$action->decision] }} · {{ $case::REASONS[$action->reason] }}</strong>
                    <div>{{ $action->created_at }} · 管理員 #{{ $action->actor_id }} · 批次 {{ substr($action->batch, 0, 8) }}</div>
                    @if ($action->appealed_at)
                        <div class="alert alert-warning my-2">申訴 · {{ $case::APPEALS[$action->appeal] }} · {{ $action->appealed_at }}</div>
                    @endif
                    @if ($action->upheld_at)
                        <div>維持處置 · {{ $case::REASONS[$action->uphold_reason] }} · {{ $action->upheld_at }} · 管理員 #{{ $action->upheld_by }}</div>
                    @endif
                    @if ($action->undone_at)
                        <div>已復原 · {{ $case::REASONS[$action->undo_reason] }} · {{ $action->undone_at }} · 管理員 #{{ $action->undone_by }}</div>
                    @elseif ($preview->isNotEmpty() && $action->id == $case->action_id)
                        <form class="d-flex flex-wrap align-items-center mt-2" method="post" action="{{ route('admin.social.moderation.resolve', $action->id) }}">
                            @csrf
                            @include('backend.social.moderation.reason')
                            @if ($action->appealed_at && !$action->upheld_at)
                                <button class="btn btn-outline-secondary mr-2 my-1" name="resolution" value="uphold">維持處置</button>
                            @endif
                            <button class="btn btn-outline-primary my-1" name="resolution" value="undo">復原這筆處置</button>
                        </form>
                    @endif
                </div>
            @empty
                尚無處置紀錄。
            @endforelse
        </x-slot>
    </x-backend.card>
@endsection
