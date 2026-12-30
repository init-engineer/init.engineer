<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class Captcha implements ValidationRule
{
    public static function rules(string $action): array
    {
        return config('boilerplate.access.captcha.'.$action)
            ? ['bail', 'required', 'string', 'max:4096', new self()]
            : ['exclude'];
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $config = config('boilerplate.access.captcha.configs');
        try {
            $response = Http::asForm()->timeout($config['options']['timeout'])
                ->post('https://www.google.com/recaptcha/api/siteverify', [
                    'secret' => $config['secret_key'],
                    'remoteip' => request()->ip(),
                    'response' => $value,
                ]);
            if ($response->successful() && $response->json('success') === true) {
                return;
            }
        } catch (ConnectionException) {
            // A verification outage must not silently disable the configured policy.
        }

        $fail(__('The captcha was invalid.'));
    }
}
