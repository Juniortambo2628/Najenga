<?php

namespace App\Models;

use App\Models\Concerns\InZone;
use App\Models\Concerns\RecordsRevisions;
use App\Models\Concerns\TrashedForThirtyDays;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProjectTimeline extends Model
{
    use HasFactory, RecordsRevisions, TrashedForThirtyDays, InZone;

    protected $table = 'project_timelines';

    protected $fillable = [
        'project_id',
        'zone_id',
        'title',
        'description',
        'start_date',
        'end_date',
        'status',
        'priority',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
        ];
    }

    /**
     * Get the project this timeline belongs to.
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * What must be true before the milestone counts as done.
     */
    public function checkpoints(): HasMany
    {
        return $this->hasMany(MilestoneCheckpoint::class)->orderBy('position')->orderBy('id');
    }
}
