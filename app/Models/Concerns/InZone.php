<?php

namespace App\Models\Concerns;

use App\Models\ProjectZone;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A record that can be put in one of its project's zones (a milestone, an
 * expense, a photo, a document). It keeps its zone only while it stays in the
 * zone's project: moved to another project, it leaves the zone.
 */
trait InZone
{
    public static function bootInZone(): void
    {
        static::saving(function ($model) {
            if ($model->zone_id && ($model->isDirty('project_id') || $model->isDirty('zone_id'))
                && ! ProjectZone::whereKey($model->zone_id)->where('project_id', $model->project_id)->exists()) {
                $model->zone_id = null;
            }
        });
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(ProjectZone::class, 'zone_id');
    }
}
