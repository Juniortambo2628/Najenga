<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * A project's floor plan: the plan as an image, and its rooms as shapes on it
 * (x and y from 0 to 1 across the image), each optionally one of the
 * project's zones.
 */
class FloorPlan extends Model implements HasMedia
{
    use HasFactory, InteractsWithMedia;

    protected $fillable = ['project_id', 'document_id', 'user_id', 'title', 'width', 'height', 'rooms', 'read_status', 'read_error', 'read_at', 'position'];

    protected function casts(): array
    {
        return [
            'rooms' => 'array',
            'read_at' => 'datetime',
            'width' => 'integer',
            'height' => 'integer',
        ];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('plan')
            ->singleFile()
            ->acceptsFile(fn ($file) => in_array(strtolower($file->mimeType), ['image/jpeg', 'image/png', 'image/webp'], true));
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function getImageUrlAttribute(): ?string
    {
        return $this->getFirstMediaUrl('plan') ?: null;
    }

    /** The rooms, each with a key, a name, a zone (or none), an area and an outline. */
    public function roomList(): array
    {
        return array_values($this->rooms ?? []);
    }
}
