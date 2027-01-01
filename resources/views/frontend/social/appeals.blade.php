@extends('frontend.layouts.app')
@section('title', '發言處置與申訴')
@section('content')
    <div class="container py-4">
        <div class="card">
            <h3 class="card-header">發言處置與申訴</h3>
            <div class="card-body">
                <p>每筆處置可申訴一次。若有多筆暫停發言，全部到期或復原後才能再次發言。</p>
                @forelse ($actions as $action)
                    <div class="border-top py-3">
                        <h5>{{ \App\Domains\Social\Models\ModerationCase::TYPES[$action->kind] }} #{{ $action->target_id }} ·
                            {{ \App\Domains\Social\Models\ModerationCase::ACTIONS[$action->decision] }}</h5>
                        <p>{{ $action->created_at }} · {{ \App\Domains\Social\Models\ModerationCase::REASONS[$action->reason] }}</p>
                        @if ($action->undone_at)
                            已復原 · {{ $action->undone_at }}
                        @else
                            @if ($action->suspended_until)<p>暫停發言至 {{ $action->suspended_until }}</p>@endif
                            @if ($action->upheld_at)
                                維持處置 · {{ \App\Domains\Social\Models\ModerationCase::REASONS[$action->uphold_reason] }} · {{ $action->upheld_at }}
                            @elseif ($action->appealed_at)
                                申訴複核中
                            @elseif ($action->action_id == $action->id)
                                <form method="post" action="{{ route('frontend.social.appeals.store', $action->id) }}" class="form-inline">
                                    @csrf
                                    <select name="appeal" aria-label="申訴理由" class="form-control mr-2 my-1" required>
                                        <option value="">請選擇申訴理由</option>
                                        @foreach (\App\Domains\Social\Models\ModerationCase::APPEALS as $code => $label)
                                            <option value="{{ $code }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                    <button class="btn btn-info my-1">送出申訴</button>
                                </form>
                            @endif
                        @endif
                    </div>
                @empty
                    目前沒有處置紀錄。
                @endforelse
                {{ $actions->links() }}
            </div>
        </div>
    </div>
@endsection
