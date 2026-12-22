<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateReminderSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'timezone' => ['sometimes', 'required', 'timezone'],
            'enabled' => ['sometimes', 'required', 'boolean'],
        ];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), array_keys($this->rules())) as $field) {
                $validator->errors()->add((string) $field, 'This field is not allowed.');
            }
        }];
    }

    protected function passedValidation(): void
    {
        abort_if($this->validated() === [], 422, 'At least one supported setting is required.');
    }
}
