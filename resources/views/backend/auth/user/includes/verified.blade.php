@if ($user->isVerified())
    <span class="badge badge-success" data-toggle="tooltip" title="{{ displayDate($user->email_verified_at) }}">@lang('Yes')</span>
@else
    <span class="badge badge-danger">@lang('No')</span>
@endif
