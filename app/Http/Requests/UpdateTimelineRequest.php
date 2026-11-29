<?php

namespace App\Http\Requests;

use App\Rules\ZoneInProject;
use Illuminate\Foundation\Http\FormRequest;

class UpdateTimelineRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'status' => 'required|string|in:pending,in_progress,completed,delayed',
            'payment_amount' => 'nullable|numeric|min:0',
            'zone_id' => ['nullable', 'integer', new ZoneInProject($this->route('timeline')->project_id)],
        ];
    }
}
