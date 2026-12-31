@extends('backend.layouts.app')

@section('title', __('Update Cards'))

@section('content')
    <x-forms.patch :action="route('admin.social.cards.update', $cards)">
        <x-backend.card>
            <x-slot name="header">
                @lang('Update Cards')
            </x-slot>

            <x-slot name="headerActions">
                <x-utils.link class="card-header-action"
                    :href="route($cards->isInactive() && $logged_in_user->can('admin.social.cards.reactivate') ? 'admin.social.cards.deactivated' : 'admin.social.cards.index')"
                    :text="__('Cancel')" />
            </x-slot>

            <x-slot name="body">
                <div class="form-group row">
                    <div class="col-md-2 col-form-label">@lang('Author')</div>
                    <div class="col-md-10">
                        @if ($cards->model)
                            <a href="{{ route('admin.auth.user.show', $cards->model) }}">
                                {{ $cards->model->name }} ({{ $cards->model->email }})
                            </a>
                        @else
                            —
                        @endif
                    </div>
                </div>

                <div class="form-group row">
                    <div class="col-md-2 col-form-label">@lang('Picture')</div>
                    <div class="col-md-10">
                        <img src="{{ $cards->getPicture() }}" class="img-fluid rounded" style="max-height: 160px" alt="@lang('Picture')" />
                    </div>
                </div>

                <div class="form-group row">
                    <label for="content" class="col-md-2 col-form-label">@lang('Content')</label>
                    <div class="col-md-10">
                        <textarea id="content" name="content" class="form-control" rows="8" maxlength="4096" required>{{ is_string(old('content')) ? old('content') : $cards->content }}</textarea>
                    </div>
                </div>
            </x-slot>

            <x-slot name="footer">
                <button class="btn btn-sm btn-primary float-right" type="submit">@lang('Update Cards')</button>
            </x-slot>
        </x-backend.card>
    </x-forms.patch>
@endsection
