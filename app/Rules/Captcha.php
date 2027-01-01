<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class Captcha implements ValidationRule
{
    public function __construct(private readonly string $action = '')
    {
    }

    public static function rules(string $action): array
    {
        return config('boilerplate.access.captcha.'.$action)
            ? ['bail', 'required', 'string', 'max:4096', new self($action)]
            : ['exclude'];
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $result = self::siteVerify($value, request()->ip());
        if (($result['success'] ?? null) !== true || !empty($result['error-codes'])) {
            $fail(__('The captcha was invalid.'));

            return;
        }

        // A registration token is single-use. Share only its verified host on this request.
        if ($this->action === 'registration') {
            request()->attributes->set(self::class, $result['hostname'] ?? null);
        }
    }

    public static function siteVerify(#[\SensitiveParameter] string $token, ?string $remoteIp = null): ?array
    {
        $config = config('boilerplate.access.captcha.configs');
        $fields = ['secret' => $config['secret_key'], 'response' => $token];
        if ($remoteIp !== null) {
            $fields['remoteip'] = $remoteIp;
        }

        try {
            $response = Http::asForm()->withoutRedirecting()->timeout($config['options']['timeout'])
                ->post('https://www.google.com/recaptcha/api/siteverify', $fields);
            $result = $response->successful() ? $response->json() : null;

            return is_array($result) ? $result : null;
        } catch (ConnectionException) {
            return null;
        }
    }
}
