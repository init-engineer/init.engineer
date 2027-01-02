@extends('backend.layouts.app')

@section('title', __('View Cards'))

@section('content')
    <x-backend.card>
        <x-slot name="header">
            @lang('View Cards')
        </x-slot>

        <x-slot name="headerActions">
            <x-utils.link class="card-header-action" :href="route('admin.social.cards.index')" :text="__('Back')" />
        </x-slot>

        <x-slot name="body">
            <div class="row">
                <div class="col-3">
                    <div class="text-center">
                        @if ($cards->model)
                            <img src="{{ $cards->model->avatar }}" class="img-circle img-thumbnail" style="height: 128px; width: 128px; object-fit: cover;" alt="avatar">
                            <h1>{{ $cards->model->name }}</h1>
                            <h6>{{ $cards->model->email }}</h6>
                        @else
                            —
                        @endif
                    </div>
                </div><!-- col-3 -->

                <div class="col-9">
                    <table class="table table-hover">
                        <tr>
                            <th>@lang('Cards Banner')</th>
                            <td><img src="{{ $cards->getPicture() }}" class="img-fluid rounded" style="max-width: 100%;" alt="{{ old('content') ?? $cards->content }}" /></td>
                        </tr>

                        <tr>
                            <th>@lang('Content')</th>
                            <td><p>{{ $cards->content }}</p></td>
                        </tr>

                        <tr>
                            <th>@lang('Ads Config')</th>
                            <td></td>
                        </tr>

                        <tr>
                            <th>@lang('')</th>
                            <td></td>
                        </tr>
                    </table>
                </div><!-- col-9 -->
            </div><!-- row -->
        </x-slot>

        <x-slot name="footer">
            <small class="float-right text-muted">
                <strong>@lang('Cards Created'):</strong> @displayDate($cards->created_at) ({{ $cards->created_at?->diffForHumans() ?? '—' }}),
                <strong>@lang('Last Updated'):</strong> @displayDate($cards->updated_at) ({{ $cards->updated_at?->diffForHumans() ?? '—' }})

                @if($cards->trashed())
                    <strong>@lang('Cards Deleted'):</strong> @displayDate($cards->deleted_at) ({{ $cards->deleted_at->diffForHumans() }})
                @endif
            </small>
        </x-slot>
    </x-backend.card>

    @canany(\App\Domains\Social\Models\Platform::LIST_PERMISSIONS)
        <x-backend.card>
            <x-slot name="header">
                @lang('View Platform')
            </x-slot>

            <x-slot name="headerActions">
                <x-utils.link class="card-header-action" :href="route('admin.social.cards.index')" :text="__('Back')" />
            </x-slot>

            <x-slot name="body">
                <h5>外送狀態</h5>
                <ul class="pl-3">
                    @forelse ($deliveries as $delivery)
                        <li>
                            平台 #{{ $delivery['platform'] }} ·
                            @if ($delivery['status'] === 'sent')
                                已送達
                            @elseif ($delivery['status'] === 'rejected')
                                送出失敗
                                @if ($delivery['retry'])
                                    （最快於 {{ $delivery['retry'] }} 臺灣時間重試，須符合發布條件）
                                @else
                                    （已停止重試）
                                @endif
                            @else
                                送出中或結果未知，待核對，禁止重送
                            @endif
                            @if ($delivery['http'])
                                · HTTP {{ $delivery['http'] }}
                            @endif
                            @if ($delivery['attempts'])
                                · 已嘗試 {{ $delivery['attempts'] }} 次
                            @endif
                        </li>
                    @empty
                        <li>尚無外送紀錄，排程中的工作可能尚未執行。</li>
                    @endforelse
                </ul>
                <livewire:backend.social-platform-table :cards="$cards->id" />
            </x-slot>
        </x-backend.card>
    @endcanany

    <x-backend.card>
        <x-slot name="header">
            @lang('View Comments')
        </x-slot>

        <x-slot name="headerActions">
            <x-utils.link class="card-header-action" :href="route('admin.social.cards.index')" :text="__('Back')" />
        </x-slot>

        <x-slot name="body">
            <livewire:backend.social-comments-table cards="{{ $cards->id }}" />
        </x-slot>
    </x-backend.card>
@endsection
