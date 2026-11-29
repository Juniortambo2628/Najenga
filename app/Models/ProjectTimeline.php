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
        'payment_amount',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'payment_amount' => 'decimal:2',
            'payment_released_at' => 'datetime',
        ];
    }

    /**
     * Get the project this timeline belongs to.
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function paymentReleasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payment_released_by');
    }

    /** The expense its released stage payment became. */
    public function paymentExpense(): BelongsTo
    {
        return $this->belongsTo(Expense::class, 'payment_expense_id');
    }

    /**
     * Why its stage payment can't be released yet, or null when it can: it
     * has an amount, isn't released, and every checkpoint is signed off.
     */
    public function paymentBlocker(): ?string
    {
        if (! $this->payment_amount || (float) $this->payment_amount <= 0) {
            return 'This milestone has no stage payment.';
        }
        if ($this->payment_released_at) {
            return 'This payment was already released.';
        }
        $total = $this->checkpoints()->count();
        if ($total === 0) {
            return 'Add checkpoints first: a payment is released once they are all signed off.';
        }
        if ($this->checkpoints()->whereNull('signed_off_at')->exists()) {
            return 'Every checkpoint needs signing off first.';
        }

        return null;
    }

    /**
     * What must be true before the milestone counts as done.
     */
    public function checkpoints(): HasMany
    {
        return $this->hasMany(MilestoneCheckpoint::class)->orderBy('position')->orderBy('id');
    }
}
