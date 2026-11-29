<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

/**
 * One part of a project (Kitchen, Living room, Garden): its own budget, and
 * the milestones, expenses, photos and documents in it.
 */
class ProjectZone extends Model
{
    use HasFactory;

    protected $fillable = ['project_id', 'name', 'description', 'budget', 'position'];

    protected function casts(): array
    {
        return [
            'budget' => 'decimal:2',
            'position' => 'integer',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function milestones(): HasMany
    {
        return $this->hasMany(ProjectTimeline::class, 'zone_id');
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class, 'zone_id');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(Photo::class, 'zone_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class, 'zone_id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class, 'zone_id');
    }

    /** The checkpoints of the zone's milestones. */
    public function checkpoints(): HasManyThrough
    {
        return $this->hasManyThrough(MilestoneCheckpoint::class, ProjectTimeline::class, 'zone_id', 'project_timeline_id');
    }

    /** With what toSummary() reports: spending, and counts of what is in it and done. */
    public function scopeWithProgress(Builder $query): Builder
    {
        return $query
            ->withCount([
                'milestones',
                'milestones as milestones_done_count' => fn ($q) => $q->where('status', 'completed'),
                'checkpoints',
                'checkpoints as checkpoints_signed_count' => fn ($q) => $q->whereNotNull('signed_off_at'),
                'expenses',
                'photos',
                'documents',
                'tasks as open_tasks_count' => fn ($q) => $q->where('status', 'open'),
            ])
            ->withSum('expenses as spent', 'amount');
    }

    /** The zone as its card shows it (load it withProgress() first). */
    public function toSummary(): array
    {
        return [
            'id' => $this->id,
            'project_id' => $this->project_id,
            'name' => $this->name,
            'description' => $this->description,
            'budget' => $this->budget !== null ? (float) $this->budget : null,
            'spent' => (float) ($this->spent ?? 0),
            'position' => $this->position,
            'counts' => [
                'milestones' => (int) $this->milestones_count,
                'milestones_done' => (int) $this->milestones_done_count,
                'checkpoints' => (int) $this->checkpoints_count,
                'checkpoints_signed' => (int) $this->checkpoints_signed_count,
                'expenses' => (int) $this->expenses_count,
                'photos' => (int) $this->photos_count,
                'documents' => (int) $this->documents_count,
                'open_tasks' => (int) $this->open_tasks_count,
            ],
        ];
    }
}
