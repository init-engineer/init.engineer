@extends('frontend.layouts.app')

@section('title', '雙重驗證')

@section('content')
    <div class="container py-4">
        <h1>雙重驗證</h1>
        <x-forms.post :action="route(Route::currentRouteName())">
            <p>請在五分鐘內輸入驗證碼或復原碼以完成登入。</p>
            @include('frontend.auth.includes.two-factor-code')
            <button class="btn btn-dos btn-lg" type="submit">@lang('Login')</button>
            <a class="btn btn-link" href="{{ route('frontend.auth.login') }}">取消並返回登入</a>
        </x-forms.post>
    </div>
@endsection
