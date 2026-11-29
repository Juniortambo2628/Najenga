<?php

namespace App\Rules;

use App\Models\ProjectZone;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * "This zone is one of that project's", for every form that puts a record in
 * a zone (milestones, expenses, photos, documents).
 */
class ZoneInProject implements ValidationRule
{
    public function __construct(private mixed $projectId)
    {
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! $this->projectId || ! ProjectZone::whereKey($value)->where('project_id', $this->projectId)->exists()) {
            $fail('Choose one of the project\'s zones.');
        }
    }
}
