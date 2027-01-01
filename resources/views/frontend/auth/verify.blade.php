@extends('frontend.layouts.app')

@section('title', __('Verify Your E-mail Address'))
@section('meta_title', appName() . ' | ' . __('Verify Your E-mail Address'))
@section('meta_description', appName() . ' | ' . __('Verify Your E-mail Address'))

@section('content')
    <div class="container py-4">
        <div class="row justify-content-center">
            <div class="col-md-8">
                <x-frontend.card>
                    <x-slot name="header">
                        @lang('Verify Your E-mail Address')
                    </x-slot>

                    <x-slot name="body">
                        @if (filled($logged_in_user->email))
                            @lang('Before proceeding, please check your email for a verification link.')
                        @endif
                        @if ($logged_in_user->canProvideVerificationEmail())
                            <x-forms.post :action="route('frontend.auth.verification.resend')">
                                <label for="email">@lang('E-mail Address')</label>
                                <input type="email" id="email" name="email" class="form-control input-black mb-3"
                                    value="{{ is_string(old('email')) ? old('email') : $logged_in_user->email }}"
                                    maxlength="191" autocomplete="email" required />
                                @include('frontend.auth.includes.risk-challenge', ['action' => 'resend'])
                                <button class="btn btn-dos" type="submit">@lang('Verify E-mail Address')</button>
                            </x-forms.post>
                        @else
                            @lang('If you did not receive the email')

                            <x-forms.post :action="route('frontend.auth.verification.resend')" class="d-inline">
                                @include('frontend.auth.includes.risk-challenge', ['action' => 'resend'])
                                <button class="btn btn-link p-0 m-0 align-baseline" type="submit">@lang('click here to request another').</button>
                            </x-forms.post>
                        @endif
                    </x-slot>
                </x-frontend.card>
            </div><!--col-md-8-->
        </div><!--row-->
    </div><!--container-->
@endsection
