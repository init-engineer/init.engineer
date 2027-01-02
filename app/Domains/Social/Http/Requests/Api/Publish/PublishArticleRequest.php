<?php

namespace App\Domains\Social\Http\Requests\Api\Publish;

use App\Domains\Social\Services\Image\ImagesGenerator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Class PublishArticleRequest.
 */
class PublishArticleRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'content' => ['required', 'string', 'min:30', 'max:4096'],
            'config.theme' => ['required', 'string', Rule::in(ImagesGenerator::THEMES)],
            'config.font' => ['required', 'string', Rule::in(array_keys(ImagesGenerator::FONTS))],
        ];
    }
}
