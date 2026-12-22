<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreReminderSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'channel' => ['required', 'string', Rule::in(['email', 'telegram'])],
            'email' => ['required_if:channel,email', 'exclude_unless:channel,email', 'email:rfc', 'max:254'],
            'timezone' => ['required', 'timezone'],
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
}
