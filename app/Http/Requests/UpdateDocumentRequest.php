<?php

namespace App\Http\Requests;

use App\Rules\FolderInProject;
use App\Rules\ZoneInProject;
use Illuminate\Foundation\Http\FormRequest;

class UpdateDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('document'));
    }

    public function rules(): array
    {
        return [
            'title' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'category' => 'sometimes|string|in:drawing,permit,invoice,quote,ticket,other',
            'document_date' => 'nullable|date',
            'zone_id' => ['nullable', 'integer', new ZoneInProject($this->route('document')->project_id)],
            'folder_id' => ['nullable', 'exists:folders,id', new FolderInProject($this->route('document')->project_id)],
        ];
    }
}
