<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;

/**
 * Something on the calendar at a time: a meeting with the team, a site visit,
 * a flight. Times are kept in UTC and shown in the display timezone.
 */
class CalendarEvent extends Model
{
    protected $table = 'events';

    public const KINDS = ['meeting', 'site_visit', 'inspection', 'delivery', 'flight', 'other'];

    /** Minutes before the start each reminder goes out, when the event names none. */
    public const DEFAULT_REMINDERS = [
        'flight' => [1440, 180],
        'meeting' => [1440, 60],
        'site_visit' => [1440, 60],
        'inspection' => [1440, 60],
        'delivery' => [1440],
        'other' => [60],
    ];

    protected $fillable = [
        'project_id', 'user_id', 'kind', 'title', 'description', 'location', 'starts_at', 'ends_at',
        'all_day', 'reminders', 'sequence', 'uid', 'sourceable_type', 'sourceable_id',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'all_day' => 'boolean',
            'reminders' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (CalendarEvent $event) {
            $event->uid ??= Str::uuid() . '@' . (parse_url(config('app.url'), PHP_URL_HOST) ?: 'najenga');
        });
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function organizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function attendees(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'event_attendees', 'event_id')
            ->withPivot('response', 'responded_at')
            ->withTimestamps();
    }

    public function sourceable(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return array<int, int> minutes before the start */
    public function reminderMinutes(): array
    {
        return array_values(array_map('intval', $this->reminders ?? self::DEFAULT_REMINDERS[$this->kind] ?? [60]));
    }

    /** When it ends: its own end, else an hour after it starts (the day, when all-day). */
    public function endsAt(): CarbonImmutable
    {
        if ($this->ends_at) {
            return $this->ends_at;
        }

        return $this->all_day ? $this->starts_at->addDay() : $this->starts_at->addHour();
    }

    /** Everyone to tell about it: the organizer and the attendees, each once. */
    public function people(): \Illuminate\Support\Collection
    {
        return $this->attendees->when($this->organizer, fn ($c) => $c->prepend($this->organizer))->unique('id')->values();
    }

    /** Events the user can see: on their projects, or ones they organize or are invited to. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereIn($this->qualifyColumn('project_id'), Project::accessibleBy($user)->select('id'))
            ->orWhere($this->qualifyColumn('user_id'), $user->id)
            ->orWhereHas('attendees', fn (Builder $a) => $a->where('users.id', $user->id)));
    }

    /** Events overlapping [from, to). */
    public function scopeBetween(Builder $query, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return $query->where('starts_at', '<', $to)
            ->where(fn (Builder $q) => $q->where('ends_at', '>=', $from)->orWhere(fn ($q) => $q->whereNull('ends_at')->where('starts_at', '>=', $from->subDay())));
    }
}
