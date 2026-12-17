<?php

namespace App\Http\Requests\Api\App;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCarotRechargeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'transaction_code' => [
                'nullable',
                'string',
                'max:191',
                Rule::unique('carot_recharges', 'provider_topup_id')->ignore($this->route('id')),
            ],
            'provider_topup_id' => ['nullable', 'string', 'max:191', Rule::unique('carot_recharges', 'provider_topup_id')->ignore($this->route('id'))],
            'provider_balance_after' => ['nullable', 'numeric', 'min:0', 'max:9999999999999999.99'],
            'message' => ['nullable', 'string', 'max:4000'],
            'api_response' => ['nullable', 'array'],
        ];
    }
}
