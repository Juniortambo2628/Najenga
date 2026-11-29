<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;
use Okjt\Kit\Accounts\HasAccounts;

class User extends Authenticatable implements PasskeyUser
{
    use HasAccounts, HasFactory, Notifiable, PasskeyAuthenticatable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'username',
        'email',
        'password',
        'first_name',
        'last_name',
        'phone',
        'role',
        'status',
        'telegram_chat_id',
        'whatsapp_wa_id',
        'whatsapp_verified_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * What each preference is until the user changes it on the Settings page.
     */
    public const PREFERENCE_DEFAULTS = [
        // New expenses start in this currency.
        'currency' => 'KES',
        // In-app notifications when someone changes a project you're on.
        'activity_notifications' => true,
        // The weekly email summing up what came in on WhatsApp.
        'weekly_digest' => true,
        // Emails when something needs you: a to-do assigned to you, a
        // mention, a meeting invite, a receipt of yours rejected.
        'email_updates' => true,
        // Emails before flights, meetings and to-dos that are due.
        'email_reminders' => true,
        // A morning email: what's due today, overdue, and on your calendar.
        'daily_digest' => true,
        // Reminders by WhatsApp too, once the number is verified.
        'whatsapp_reminders' => true,
    ];

    /** One preference, or its default. */
    public function preference(string $key): mixed
    {
        return ($this->preferences ?? [])[$key] ?? self::PREFERENCE_DEFAULTS[$key] ?? null;
    }

    /** Every preference, defaults filled in. */
    public function allPreferences(): array
    {
        return array_merge(self::PREFERENCE_DEFAULTS, array_intersect_key($this->preferences ?? [], self::PREFERENCE_DEFAULTS));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_superadmin' => 'boolean',
            'email_verified_at' => 'datetime',
            'seen_at' => 'datetime',
            'tour_completed_at' => 'datetime',
            'preferences' => 'array',
            'whatsapp_verified_at' => 'datetime',
            'password' => 'hashed',
            'login_notifications_enabled' => 'boolean',
            'last_login_context' => 'array',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    /**
     * Whether the user has completed two-factor setup.
     */
    public function hasEnabledTwoFactorAuthentication(): bool
    {
        return ! is_null($this->two_factor_secret) && ! is_null($this->two_factor_confirmed_at);
    }

    /**
     * Get the user's full name.
     */
    public function getNameAttribute(): string
    {
        return "{$this->first_name} {$this->last_name}";
    }

    /**
     * Projects owned by this client.
     */
    public function clientProjects(): HasMany
    {
        return $this->hasMany(Project::class, 'client_id');
    }

    /**
     * Projects managed by this user.
     */
    public function managedProjects(): HasMany
    {
        return $this->hasMany(Project::class, 'manager_id');
    }

    /**
     * Get all expenses created by the user.
     */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    /**
     * Get all photos uploaded by the user.
     */
    public function photos(): HasMany
    {
        return $this->hasMany(Photo::class);
    }

    public function conversations()
    {
        return $this->belongsToMany(Conversation::class)->withTimestamps();
    }

    /**
     * Get all documents uploaded by the user.
     */
    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    /**
     * Get the activity logs for the user.
     */
    public function activityLogs(): HasMany
    {
        return $this->hasMany(ActivityLog::class);
    }
    /**
     * The projects that belong to the user.
     */
    public function projects(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Project::class)->withPivot('role')->withTimestamps();
    }

    /** Their Google Calendar connection, when they made one. */
    public function googleCalendar(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(GoogleCalendarAccount::class);
    }
}
