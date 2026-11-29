<?php

use App\Support\Migrations\ForeignKeys;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Google Calendar, two ways: each person's connection (tokens encrypted), the
 * "Najenga" calendar made in their account, and which Google event is their
 * copy of which Najenga event.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('google_calendar_accounts', function (Blueprint $table) {
            $table->id();
            ForeignKeys::column($table, 'user_id', 'users')->unique();
            ForeignKeys::constrain($table, 'user_id', 'users', 'cascade');
            $table->string('google_email', 191)->nullable();
            $table->text('access_token');
            $table->text('refresh_token')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->string('calendar_id', 191)->nullable();
            $table->text('sync_token')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->string('error', 191)->nullable();
            $table->timestamps();
        });

        Schema::create('google_event_links', function (Blueprint $table) {
            $table->id();
            ForeignKeys::column($table, 'event_id', 'events');
            ForeignKeys::constrain($table, 'event_id', 'events', 'cascade');
            ForeignKeys::column($table, 'user_id', 'users');
            ForeignKeys::constrain($table, 'user_id', 'users', 'cascade');
            $table->string('google_event_id', 191);
            $table->string('etag', 191)->nullable();
            $table->timestamps();

            $table->unique(['event_id', 'user_id']);
            $table->index(['user_id', 'google_event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('google_event_links');
        Schema::dropIfExists('google_calendar_accounts');
    }
};
