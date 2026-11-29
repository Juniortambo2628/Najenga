<?php

namespace App\Http\Requests;

use App\Models\Task;
use App\Rules\ZoneInProject;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Adding or changing a to-do. On a change, the project can't move. */
class StoreTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'project_id' => [$this->isMethod('post') ? 'required' : 'prohibited', 'integer', 'exists:projects,id'],
            'title' => ['required', 'string', 'max:191'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'due_on' => ['nullable', 'date_format:Y-m-d'],
            'due_time' => ['nullable', 'date_format:H:i'],
            'priority' => ['sometimes', Rule::in(Task::PRIORITIES)],
            'assignee_id' => ['nullable', 'integer', 'exists:users,id'],
            'zone_id' => ['nullable', 'integer', new ZoneInProject($this->isMethod('post') ? $this->input('project_id') : $this->route('task')?->project_id)],
        ];
    }

    public function messages(): array
    {
        return ['title.required' => 'Say what needs doing.'];
    }

    public function withValidator($validator): void
    {
        // A time needs a day to be on.
        $validator->after(function ($v) {
            if ($this->filled('due_time') && ! $this->filled('due_on')) {
                $v->errors()->add('due_on', 'Pick the day it is due.');
            }
        });
    }
}
