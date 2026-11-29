<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Which Google event is a person's copy of a Najenga event. */
class GoogleEventLink extends Model
{
    protected $fillable = ['event_id', 'user_id', 'google_event_id', 'etag'];
}
