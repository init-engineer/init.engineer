<?php

namespace App\Domains\Companie\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Class StoreCompanieRequest.
 */
class StoreCompanieRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        $company = $this->route('companie');

        return $this->user() && (!$this->isMethod('PATCH') || ($company?->ownedBy($this->user()) && !$company->blockade));
    }

    protected function failedAuthorization(): void
    {
        abort(403);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        $editing = $this->isMethod('PATCH');

        return [
            'name' => ['required', 'string', 'max:191'],
            'logo' => [Rule::prohibitedIf($editing), 'nullable', 'image', 'mimes:jpg,jpeg,png', 'dimensions:width=512,height=512', 'max:2048'],
            'banner' => [Rule::prohibitedIf($editing), 'nullable', 'image', 'mimes:jpg,jpeg,png', 'dimensions:width=1280,height=720', 'max:2048'],
            'pictures' => [Rule::prohibitedIf($editing), 'sometimes', 'array', 'list', 'max:10'],
            'pictures.*' => ['required', 'image', 'mimes:jpg,jpeg,png', 'max:2048'],
            'area' => ['required', 'string', Rule::in([
                '臺北市', '新北市', '桃園市', '臺中市', '臺南市',
                '高雄市', '基隆市', '新竹市', '嘉義市', '新竹縣',
                '苗栗縣', '彰化縣', '南投縣', '雲林縣', '嘉義縣',
                '屏東縣', '宜蘭縣', '花蓮縣', '臺東縣', '澎湖縣',
                '金門縣', '連江縣', '海外',
            ])],
            'address' => ['required', 'string', 'max:191'],
            'scale' => ['nullable', 'integer', 'between:0,2147483647'],
            'tax' => ['nullable', 'string', 'max:8'],
            'capital' => ['nullable', 'integer', 'between:0,2147483647'],
            'email' => ['required', 'email', 'max:191'],
            'phone' => ['nullable', 'string', 'max:191'],
            'description' => ['nullable', 'string', 'max:191'],
            'contents' => ['prohibits:sections', 'sometimes', 'array', 'max:10'],
            'contents.*' => ['nullable', 'string', 'max:2000'],
            'sections' => [Rule::prohibitedIf(!$editing), 'array', 'list', 'max:10'],
            'sections.*' => ['array:title,body'],
            'sections.*.title' => ['required', 'string', 'distinct', 'max:191'],
            'sections.*.body' => ['present', 'nullable', 'string', 'max:2000'],
        ];
    }
}
