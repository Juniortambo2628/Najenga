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
        'expected_mm', 'tolerance_mm', 'measured_mm',
        'photo_check_status', 'photo_check_verdict', 'photo_check_note', 'photo_checked_at',
    ];

    /** The tolerance when a measurement is asked for without one, in mm. */
    public const DEFAULT_TOLERANCE_MM = 10;

    protected function casts(): array
    {
        return [
            'requires_photo' => 'boolean',
            'done_at' => 'datetime',
            'signed_off_at' => 'datetime',
            'position' => 'integer',
            'expected_mm' => 'integer',
            'tolerance_mm' => 'integer',
            'measured_mm' => 'integer',
            'photo_checked_at' => 'datetime',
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

    /** How far the measurement is from the drawing, in mm (+ over, - under), or null. */
    public function deviationMm(): ?int
    {
        return $this->expected_mm !== null && $this->measured_mm !== null ? $this->measured_mm - $this->expected_mm : null;
    }

    /** Measured further from the drawing than its tolerance allows. */
    public function outOfTolerance(): bool
    {
        $deviation = $this->deviationMm();

        return $deviation !== null && abs($deviation) > ($this->tolerance_mm ?? self::DEFAULT_TOLERANCE_MM);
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
