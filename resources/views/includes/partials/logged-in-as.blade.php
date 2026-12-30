@if (is_impersonating('web'))
    <div class="alert alert-warning pt-1 pb-1 mb-0">
        {{ __('You are currently logged in as :name.', ['name' => $logged_in_user->name]) }} <a href="{{ route('impersonate.leave') }}">@lang('Return to your account')</a>.
    </div><!--alert alert-warning-->
@endif
