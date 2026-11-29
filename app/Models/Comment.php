<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Comment extends Model
{
    use HasFactory;

    /** The author's columns sent with a comment; the name is appended from these. */
    public const AUTHOR = 'user:id,first_name,last_name,email';

    protected $fillable = ['body', 'user_id', 'commentable_id', 'commentable_type', 'parent_id'];

    public function commentable()
    {
        return $this->morphTo();
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function parent()
    {
        return $this->belongsTo(Comment::class, 'parent_id');
    }

    public function replies()
    {
        return $this->hasMany(Comment::class, 'parent_id')->with(self::AUTHOR);
    }
}
