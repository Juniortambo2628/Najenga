<?php

namespace App\Models;

use App\Models\Concerns\RecordsRevisions;
use App\Models\Concerns\TrashedForThirtyDays;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Receipt extends Model
{
    use HasFactory, RecordsRevisions, TrashedForThirtyDays;

    protected $fillable = [
        'expense_id',
        'filename',
        'original_name',
        'file_path',
        'file_size',
        'mime_type',
        'ocr_data',
        'ocr_confidence',
        'extracted_text',
        'extracted_amount',
        'extracted_date',
        'extracted_merchant',
        'extracted_receipt_id',
        'ocr_language',
        'ocr_provider',
        'processed_at',
        'amount_confidence',
        'date_confidence',
        'merchant_confidence',
        'receipt_id_confidence',
        'needs_verification',
        'verification_status',
        'rejection_reason',
        'reviewed_by',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'ocr_data' => 'json',
            'ocr_confidence' => 'decimal:2',
            'extracted_amount' => 'decimal:2',
            'extracted_date' => 'date',
            'needs_verification' => 'boolean',
            'reviewed_at' => 'datetime',
        ];
    }

    /** A receipt's versions belong to its expense's project. */
    public function revisionProjectId(): ?int
    {
        return $this->expense()->value('project_id');
    }

    /** OCR bookkeeping alone isn't a change worth a version. */
    public function revisionIgnored(): array
    {
        return ['processed_at', 'reviewed_at'];
    }

    /** Who verified or rejected it (null when it verified itself). */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * Get the expense this receipt belongs to.
     */
    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }
}
