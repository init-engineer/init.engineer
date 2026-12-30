<?php

namespace App\Rules;

use App\Domains\Auth\Models\User;
use App\Domains\Auth\Rules\UnusedPassword;
use Closure;
use Illuminate\Validation\Rules\Password;
use ZxcvbnPhp\Zxcvbn;

final class PasswordRules
{
    public static function login(): array
    {
        return ['bail', 'required', 'string', 'max:100'];
    }

    public static function register(mixed $email): array
    {
        return [
            ...self::login(),
            'confirmed',
            'min:8',
            static function (string $attribute, string $value, Closure $fail) use ($email): void {
                // Never allow bcrypt to silently truncate new passwords.
                if ((config('hashing.driver') === 'bcrypt' && strlen($value) > 72)
                    || str_contains($value, "\0") || password_get_info($value)['algo'] !== null) {
                    $fail(__('Please choose a different password.'));

                    return;
                }

                $email = is_string($email) ? mb_substr($email, 0, 255) : '';
                $host = parse_url(config('app.url'), PHP_URL_HOST);
                $words = array_filter([
                    $email,
                    explode('@', $email)[0],
                    config('app.name'),
                    ...preg_split('/[._-]/', (string) $host),
                ], static fn ($word) => mb_strlen((string) $word) >= 3);

                foreach ($words as $word) {
                    similar_text(mb_strtolower($word), mb_strtolower($value), $similarity);
                    if (mb_stripos($value, $word) !== false || $similarity >= 75) {
                        $fail(__('Please choose a password unrelated to your account or this site.'));

                        return;
                    }
                }

                if ((new Zxcvbn())->passwordStrength($value, array_values($words))['score'] < 3) {
                    $fail(__('Please choose a stronger password.'));
                }
            },
            Password::min(8)->uncompromised(),
        ];
    }

    public static function changePassword(User $user, ?string $oldPassword = null): array
    {
        $rules = [...self::register($user->email), new UnusedPassword($user)];
        if ($oldPassword) {
            $rules[] = 'different:'.$oldPassword;
        }

        return $rules;
    }
}
