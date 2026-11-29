<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Which Google event is a person's copy of a to-do. */
class GoogleTaskLink extends Model
{
    protected $fillable = ['task_id', 'user_id', 'google_event_id', 'etag'];
}
