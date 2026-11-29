<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A project's report on one week: the facts per zone, and Claude's write-up. */
class WeeklyReport extends Model
{
    protected $fillable = ['project_id', 'user_id', 'week_start', 'week_end', 'facts', 'summary', 'status', 'error', 'sent_at', 'sent_to'];

    protected function casts(): array
    {
        return [
            'week_start' => 'date',
            'week_end' => 'date',
            'facts' => 'array',
            'summary' => 'array',
            'sent_at' => 'datetime',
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
}
