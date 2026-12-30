<?php

namespace App\Domains\Auth\Http\Requests\Frontend\Auth;

use Illuminate\Foundation\Http\FormRequest;
use App\Rules\PasswordRules;

/**
 * Class UpdatePasswordRequest.
 *
 * @extends FormRequest
 */
class UpdatePasswordRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'max:100'],
            'password' => PasswordRules::changePassword(
                $this->user(),
                config('boilerplate.access.user.password_history') ? 'current_password' : null
            ),
        ];
    }
}
