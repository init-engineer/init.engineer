<?php

namespace App\Domains\Social\Http\Requests\Backend\Ads;

use App\Domains\Social\Models\Ads;
use App\Domains\Social\Services\Image\Banner;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Class StoreAdsRequest.
 */
class StoreAdsRequest extends FormRequest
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
        $needsBanner = in_array($this->input('type'), [Ads::TYPE_BANNER, Ads::TYPE_ALL], true);
        $existing = $this->route('ads');

        return [
            'type' => ['required', Rule::in([Ads::TYPE_ALL, Ads::TYPE_BANNER, Ads::TYPE_CONTENT])],
            'name' => ['required', 'string', 'max:191'],
            'content' => ['required_if:type,'.Ads::TYPE_ALL.','.Ads::TYPE_CONTENT, 'nullable', 'string', 'max:1024'],
            'ads_banner' => [
                Rule::requiredIf(fn () => $needsBanner && !$this->hasFile('ads_banner')
                    && (!$existing instanceof Ads || !Banner::load($existing->picture ?? []))),
                'bail', 'nullable', 'image', 'max:10240', 'dimensions:width=960,height=240',
                function ($attribute, $file, $fail) {
                    if (!Banner::decode($file->get())) {
                        $fail('橫幅無法讀取，請重新上傳 960 × 240 圖片。');
                    }
                },
            ],
            'probability' => ['required', 'integer', 'min:1', 'max:10000'],
            'render' => ['sometimes', 'in:1'],
            'payment' => ['sometimes', 'in:1'],
            'active' => ['sometimes', 'in:1'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after_or_equal:starts_at'],
        ];
    }
}
