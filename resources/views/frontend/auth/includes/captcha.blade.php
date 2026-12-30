@if (config('boilerplate.access.captcha.'.$action))
    <div data-captcha-sitekey="{{ config('boilerplate.access.captcha.configs.site_key') }}"
         data-badge="{{ config('boilerplate.access.captcha.configs.options.location') }}"></div>
    @once
        @push('after-scripts')
            <script>
                window.initializeCaptcha = function () {
                    document.querySelectorAll('[data-captcha-sitekey]').forEach(element => {
                        const form = element.closest('form');
                        const widget = grecaptcha.render(element, {
                            sitekey: element.dataset.captchaSitekey,
                            badge: element.dataset.badge,
                            size: 'invisible',
                            callback: () => HTMLFormElement.prototype.submit.call(form),
                        });
                        form.addEventListener('submit', event => {
                            event.preventDefault();
                            grecaptcha.execute(widget);
                        });
                    });
                };
            </script>
            <script src="https://www.google.com/recaptcha/api.js?onload=initializeCaptcha&render=explicit" async defer></script>
        @endpush
    @endonce
@endif
