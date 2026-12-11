<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class AnalyzeFoodLabelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'dietary_preferences' => ['sometimes', 'array', 'max:20'],
            'dietary_preferences.*' => ['string', 'distinct', 'in:low_salt,low_sugar,low_fat,low_calorie,vegetarian,vegan,pescatarian,halal,no_pork,no_beef,gluten_free,dairy_free,lactose_free'],
            'allergens_to_avoid' => ['sometimes', 'array', 'max:20'],
            'allergens_to_avoid.*' => ['string', 'distinct', 'max:80'],
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'success' => false,
            'message' => 'The uploaded image is invalid.',
            'errors' => $validator->errors(),
        ], 422));
    }
}
