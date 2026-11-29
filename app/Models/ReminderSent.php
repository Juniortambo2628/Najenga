<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A reminder that went out, so the same one never goes twice. */
class ReminderSent extends Model
{
    protected $table = 'reminders_sent';

    public $timestamps = false;

    protected $fillable = ['remindable_type', 'remindable_id', 'user_id', 'slot', 'sent_at'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }

    /** Record it unless it was already sent; true when this call is the one that sends it. */
    public static function claim(Model $remindable, User $user, string $slot): bool
    {
        $row = static::firstOrCreate(
            ['remindable_type' => $remindable->getMorphClass(), 'remindable_id' => $remindable->getKey(), 'user_id' => $user->id, 'slot' => $slot],
            ['sent_at' => now()],
        );

        return $row->wasRecentlyCreated;
    }
}
