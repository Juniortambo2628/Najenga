<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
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

    protected $fillable = ['project_id', 'document_id', 'photo_id', 'user_id', 'title', 'level', 'width', 'height', 'rooms', 'openings', 'read_status', 'read_error', 'read_at', 'position'];

    protected function casts(): array
    {
        return [
            'rooms' => 'array',
            'openings' => 'array',
            'level' => 'integer',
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

    public function pins(): HasMany
    {
        return $this->hasMany(PlanPin::class)->latest('id');
    }

    /** The room a point falls in (the last one drawn wins where rooms overlap), or null. */
    public function roomAt(float $x, float $y): ?array
    {
        $found = null;
        foreach ($this->roomList() as $room) {
            if (self::inside($x, $y, $room['outline'] ?? [])) {
                $found = $room;
            }
        }

        return $found;
    }

    /** Whether a point is inside a polygon (ray casting). */
    public static function inside(float $x, float $y, array $outline): bool
    {
        $in = false;
        $n = count($outline);
        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            [$xi, $yi] = $outline[$i];
            [$xj, $yj] = $outline[$j];
            if ((($yi > $y) !== ($yj > $y)) && ($x < ($xj - $xi) * ($y - $yi) / (($yj - $yi) ?: 1e-12) + $xi)) {
                $in = ! $in;
            }
        }

        return $in;
    }

    public function photo(): BelongsTo
    {
        return $this->belongsTo(Photo::class);
    }

    /**
     * The plan's image: its own (a PDF's page drawn, or an upload), or else
     * the uploaded image it was made from, used in place: a document that is
     * an image, or a photo of the paper plan (its 1200 px preview when made).
     */
    public function imageMedia(): ?\Spatie\MediaLibrary\MediaCollections\Models\Media
    {
        if ($own = $this->getFirstMedia('plan')) {
            return $own;
        }
        $doc = $this->document?->getFirstMedia('files');
        if ($doc && str_starts_with((string) $doc->mime_type, 'image/')) {
            return $doc;
        }

        return $this->photo?->getFirstMedia('photos');
    }

    public function getImageUrlAttribute(): ?string
    {
        $media = $this->imageMedia();
        if (! $media) {
            return null;
        }

        return $media->collection_name === 'photos' && $media->hasGeneratedConversion('preview') ? $media->getUrl('preview') : ($media->getUrl() ?: null);
    }

    /** The image file to read rooms from, and its type. */
    public function imageFile(): ?array
    {
        $media = $this->imageMedia();
        if (! $media) {
            return null;
        }
        $path = $media->collection_name === 'photos' && $media->hasGeneratedConversion('preview') ? $media->getPath('preview') : $media->getPath();

        return [$path, mime_content_type($path) ?: $media->mime_type];
    }

    /** The rooms, each with a key, a name, a zone (or none), an area and an outline. */
    public function roomList(): array
    {
        return array_values($this->rooms ?? []);
    }

    /** Its doors and windows: each {key, kind: door|window, at: [x, y], width_m}. */
    public function openingList(): array
    {
        return array_values($this->openings ?? []);
    }
}
