<?php

namespace App\Http\Requests;

use App\Models\Project;
use Illuminate\Foundation\Http\FormRequest;

class StoreZoneRequest extends FormRequest
{
    public function authorize(): bool
    {
        $project = Project::find($this->input('project_id'));

        return ! $project || $this->user()->can('update', $project);
    }

    public function rules(): array
    {
        return [
            'project_id' => 'required|exists:projects,id,deleted_at,NULL',
            'name' => 'required|string|max:191',
            'description' => 'nullable|string|max:2000',
            'budget' => 'nullable|numeric|min:0',
        ];
    }
}
