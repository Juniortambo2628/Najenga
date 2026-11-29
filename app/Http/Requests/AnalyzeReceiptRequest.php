<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AnalyzeReceiptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'receipt' => 'required|file|mimes:jpg,jpeg,png,pdf|max:102400',
            // The project the page has chosen: to-dos found in the file are suggested for it.
            'project_id' => 'nullable|integer',
        ];
    }
}
