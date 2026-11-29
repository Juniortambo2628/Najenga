<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something that must be true before a milestone counts as done ("Waste pipe
 * 450 mm from the corner"). The team marks it done, with a photo where it asks
 * for one; the project's client then signs it off.
 */
class MilestoneCheckpoint extends Model
{
    use HasFactory;

    protected $fillable = [
        'project_timeline_id', 'title', 'requires_photo', 'photo_id', 'note',
        'done_at', 'done_by', 'signed_off_at', 'signed_off_by', 'position',
    ];

    protected function casts(): array
    {
        return [
            'requires_photo' => 'boolean',
            'done_at' => 'datetime',
            'signed_off_at' => 'datetime',
            'position' => 'integer',
        ];
    }

    public function milestone(): BelongsTo
    {
        return $this->belongsTo(ProjectTimeline::class, 'project_timeline_id');
    }

    public function photo(): BelongsTo
    {
        return $this->belongsTo(Photo::class);
    }

    public function doneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'done_by');
    }

    public function signedOffBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_off_by');
    }

    /** pending, done (waiting for sign-off) or signed_off. */
    public function state(): string
    {
        return match (true) {
            $this->signed_off_at !== null => 'signed_off',
            $this->done_at !== null => 'done',
            default => 'pending',
        };
    }
}
