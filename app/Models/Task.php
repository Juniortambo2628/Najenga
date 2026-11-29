<?php

namespace App\Models;

use App\Models\Concerns\InZone;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A to-do on a project's shared list. Due on a date, and at a time when it
 * has one (both in the display timezone).
 */
class Task extends Model
{
    use HasFactory, InZone;

    public const PRIORITIES = ['low', 'normal', 'high'];

    protected $fillable = [
        'project_id', 'zone_id', 'user_id', 'assignee_id', 'title', 'notes', 'due_on', 'due_time',
        'priority', 'status', 'completed_at', 'completed_by', 'source', 'sourceable_type', 'sourceable_id',
    ];

    protected function casts(): array
    {
        return [
            'due_on' => 'date:Y-m-d',
            'completed_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function sourceable(): MorphTo
    {
        return $this->morphTo();
    }

    public function comments(): MorphMany
    {
        return $this->morphMany(Comment::class, 'commentable');
    }

    public function isDone(): bool
    {
        return $this->status === 'done';
    }

    /** When it is due, in UTC, or null with no date. A date alone is due at the end of that day. */
    public function dueAt(): ?CarbonImmutable
    {
        if (! $this->due_on) {
            return null;
        }
        $local = CarbonImmutable::parse($this->due_on->format('Y-m-d') . ' ' . ($this->due_time ?: '23:59:59'), config('app.display_timezone'));

        return $local->utc();
    }

    /** Whose calendar it goes in: the person it's given to, else whoever added it. */
    public function calendarOwnerId(): ?int
    {
        return $this->assignee_id ?? $this->user_id;
    }

    /** It belongs on a calendar: open, with a day. */
    public function onCalendar(): bool
    {
        return ! $this->isDone() && $this->due_on !== null;
    }

    /** To-dos on the projects the user can see. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->whereIn($this->qualifyColumn('project_id'), Project::accessibleBy($user)->select('id'));
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn('status'), 'open');
    }
}
