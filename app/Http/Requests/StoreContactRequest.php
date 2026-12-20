<?php

namespace App\Http\Requests;

use App\Rules\Turnstile;
use Illuminate\Foundation\Http\FormRequest;

class StoreContactRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // The name ends up in the Reply-To header, so drop control characters (header injection).
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $this->input('name')))]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'message' => ['required', 'string', 'max:5000'],
        ];

        if (Turnstile::enabled()) {
            $rules['cf-turnstile-response'] = ['bail', 'required', 'string', new Turnstile($this->ip())];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'cf-turnstile-response.required' => __('Please complete the verification challenge.'),
        ];
    }
}
