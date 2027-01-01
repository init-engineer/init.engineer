@php
    $registration = $action === 'registration';
    $enabled = config('risk_challenge.repeated_excess') === 'enforce'
        || config('risk_challenge.'.($registration ? 'registration_burst' : 'abnormal_resend')) === 'enforce';
@endphp
@if ($enabled && ($registration || $action === 'resend'))
    <span hidden data-risk-challenge="{{ $action }}"
          @if ($registration)
              data-success-url="{{ route(homeRoute()) }}"
              @if (config('boilerplate.access.captcha.registration'))
                  data-registration-sitekey="{{ config('boilerplate.access.captcha.configs.site_key') }}"
              @endif
          @endif
    ></span>
@elseif ($action === 'resend')
    {{-- Receipts also protect retries when the challenge rules are off. --}}
    <span hidden data-verification-resend></span>
@elseif ($registration || $action === 'login')
    @include('frontend.auth.includes.captcha', ['action' => $action])
@endif
