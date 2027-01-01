@extends('backend.layouts.app')
@section('title', '來源清單')
@section('content')
    @include('backend.social.moderation.nav')
    <x-backend.card>
        <x-slot name="header">新增或更新來源</x-slot>
        <x-slot name="body">
            <p>輸入完整網域、含路徑的網址或聯絡帳號（例如 LINE:example、TG:example、WeChat:example、Discord:example）。</p>
            <p class="text-muted">只保存比對摘要，可重填同一來源更新分類。改為「未知」即可取消標記。共用網域不會單獨觸發待審。</p>
            @include('backend.social.moderation.classify')
        </x-slot>
    </x-backend.card>
    <x-backend.card>
        <x-slot name="header">來源清單</x-slot>
        <x-slot name="body">
            @forelse ($sources as $source)
                <div class="border-top py-2">
                    @include('backend.social.moderation.classify', (array) $source + ['hash' => $source->digest])
                    <details class="text-muted">
                        <summary>分類紀錄</summary>
                        @foreach ($changes->get($source->id, []) as $change)
                            <div>{{ $change->created_at }} · 管理員 #{{ $change->actor_id }} ·
                                {{ \App\Domains\Social\Services\Moderation\SourceRules::CLASSES[$change->classification] }} ·
                                {{ \App\Domains\Social\Models\ModerationCase::REASONS[$change->reason] }}</div>
                        @endforeach
                    </details>
                </div>
            @empty
                尚未標記任何來源。
            @endforelse
            {{ $sources->links() }}
        </x-slot>
    </x-backend.card>
@endsection
