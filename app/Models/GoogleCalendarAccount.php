<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One person's Google Calendar connection; the tokens are encrypted at rest. */
class GoogleCalendarAccount extends Model
{
    protected $fillable = [
        'user_id', 'google_email', 'access_token', 'refresh_token', 'token_expires_at',
        'calendar_id', 'sync_token', 'last_synced_at', 'error',
    ];

    protected $hidden = ['access_token', 'refresh_token', 'sync_token'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
