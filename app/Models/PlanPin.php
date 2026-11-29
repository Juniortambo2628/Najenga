<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A pin on a floor plan: an issue (with the to-do it opened), a photo taken
 * there, or a note; in the zone of the room it falls in.
 */
class PlanPin extends Model
{
    public const KINDS = ['issue', 'photo', 'note'];

    protected $fillable = ['floor_plan_id', 'user_id', 'kind', 'x', 'y', 'body', 'photo_id', 'task_id', 'zone_id', 'room_key', 'resolved_at'];

    protected function casts(): array
    {
        return [
            'x' => 'float',
            'y' => 'float',
            'resolved_at' => 'datetime',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(FloorPlan::class, 'floor_plan_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function photo(): BelongsTo
    {
        return $this->belongsTo(Photo::class);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(ProjectZone::class, 'zone_id');
    }

    /** Done: an issue when its to-do is done, anything else when marked resolved. */
    public function isResolved(): bool
    {
        if ($this->kind === 'issue' && $this->task) {
            return $this->task->status === 'done';
        }

        return $this->resolved_at !== null;
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'x' => $this->x,
            'y' => $this->y,
            'body' => $this->body,
            'room_key' => $this->room_key,
            'zone_id' => $this->zone_id,
            'resolved' => $this->isResolved(),
            'photo' => $this->photo ? ['id' => $this->photo->id, 'title' => $this->photo->title, 'thumb_url' => $this->photo->thumb_url] : null,
            'task' => $this->task ? ['id' => $this->task->id, 'title' => $this->task->title, 'status' => $this->task->status] : null,
            'user_name' => $this->user?->name,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
