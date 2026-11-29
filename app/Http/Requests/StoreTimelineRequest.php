<?php

namespace App\Http\Requests;

use App\Models\Project;
use App\Rules\ZoneInProject;
use Illuminate\Foundation\Http\FormRequest;

class StoreTimelineRequest extends FormRequest
{
    public function authorize(): bool
    {
        $projectId = $this->input('project_id');

        if (! $projectId) {
            return true;
        }

        $project = Project::find($projectId);

        if (! $project) {
            return true;
        }

        return $this->user()->can('update', $project);
    }

    public function rules(): array
    {
        return [
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'project_id' => 'required|exists:projects,id,deleted_at,NULL',
            'payment_amount' => 'nullable|numeric|min:0',
            'zone_id' => ['nullable', 'integer', new ZoneInProject($this->input('project_id'))],
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'status' => 'required|string|in:pending,in_progress,completed,delayed',
        ];
    }
}
