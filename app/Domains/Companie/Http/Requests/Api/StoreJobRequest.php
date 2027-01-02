<?php

namespace App\Domains\Companie\Http\Requests\Api;

use App\Domains\Companie\Models\CompanieJobs;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreJobRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'companie_id' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:191'],
            'type' => ['required', 'string', Rule::in(array_keys(CompanieJobs::TYPES))],
            'content' => ['required', 'array:scope,require,remote'],
            'content.scope' => ['required', 'string'],
            'content.require' => ['nullable', 'string'],
            'content.remote' => ['nullable', 'string'],
            'pay' => ['sometimes', 'array:type,amount'],
            'pay.type' => ['nullable', 'string'],
            'pay.amount' => ['sometimes', 'array:min,max'],
            'pay.amount.min' => ['nullable', 'numeric', 'min:0'],
            'pay.amount.max' => ['nullable', 'numeric', 'min:0', Rule::when($this->filled('pay.amount.min'), 'gte:pay.amount.min')],
        ];
    }
}
