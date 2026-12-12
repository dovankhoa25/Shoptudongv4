<?php

namespace App\Http\Requests\Category;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class StoreCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }
    public function failedValidation(\Illuminate\Contracts\Validation\Validator $validator)
    {
        throw new HttpResponseException(response()->json([
            'success' => false,
            'errors' => $validator->errors(),
        ], 422));
    }
    public function rules(): array
    {
        return [
            'game_type_id' => 'required|exists:game_types,id',
            'name' => 'required|string|max:255|unique:categories,name',
            'image' => 'nullable|file|mimes:jpeg,png,jpg,gif,webp|max:2048',
            'image_url' => 'prohibited',
            'template' => 'nullable|string',
            'is_public' => 'boolean',
            'status' => 'in:active,inactive,maintenance',
            'sort_order' => 'nullable|integer|min:0',
            'auto_capture_type' => 'nullable|in:mid,newborn,items,event_items',
            'auto_server_game_id' => 'required_with:auto_capture_type|nullable|integer|exists:server_game_login,id',
            'auto_server_id' => 'required_with:auto_capture_type|nullable|integer|exists:servers,id',
            'auto_server_index' => 'sometimes|integer|min:1|max:20',
        ];
    }

    protected function prepareForValidation()
    {
        if ($this->has('is_public')) {
            $this->merge([
                'is_public' => filter_var($this->is_public, FILTER_VALIDATE_BOOLEAN),
            ]);
        }
    }
}
