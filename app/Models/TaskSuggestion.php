<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A to-do (or calendar event) found in an upload — a flight on a ticket, a
 * quotation's last day, a meeting in a letter — waiting to be added or
 * dismissed by someone on the project.
 */
class TaskSuggestion extends Model
{
    protected $fillable = [
        'project_id', 'user_id', 'kind', 'title', 'notes', 'due_on', 'due_time', 'as_event', 'location',
        'sourceable_type', 'sourceable_id', 'source_label', 'fingerprint', 'status', 'task_id',
    ];

    protected function casts(): array
    {
        return [
            'due_on' => 'date:Y-m-d',
            'as_event' => 'boolean',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sourceable(): MorphTo
    {
        return $this->morphTo();
    }

    /** Waiting suggestions this person may act on: their own, and those on projects they can change. */
    public function scopeWaitingFor($query, User $user)
    {
        $editable = collect(Project::rolesFor($user))
            ->filter(fn ($role) => \App\Support\ProjectRole::canEdit($role))
            ->keys();

        return $query->where('status', 'pending')
            ->where(fn ($q) => $q->where('user_id', $user->id)->orWhereIn('project_id', $editable));
    }
}
