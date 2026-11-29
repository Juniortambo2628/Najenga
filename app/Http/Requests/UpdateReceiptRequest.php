<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateReceiptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function messages(): array
    {
        return ['rejection_reason.required_if' => 'Say why the receipt is rejected.'];
    }

    public function rules(): array
    {
        return [
            'verification_status' => 'required|in:pending,verified,rejected,auto_verified',
            'needs_verification' => 'boolean',
            'update_matched' => 'sometimes|boolean',
            // Whoever uploaded it is told why.
            'rejection_reason' => 'required_if:verification_status,rejected|nullable|string|max:500',
            'next' => 'sometimes|boolean',
        ];
    }
}
