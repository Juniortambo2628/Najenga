<?php

use App\Support\Migrations\ForeignKeys;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The calendar: meetings, site visits and flights (times in UTC), who is
 * invited and their answer, and which reminders have gone out.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('events', function (Blueprint $table) {
            $table->id();
            // Null for an event someone added in their own Google Calendar.
            ForeignKeys::column($table, 'project_id', 'projects')->nullable();
            ForeignKeys::constrain($table, 'project_id', 'projects', 'cascade');
            ForeignKeys::column($table, 'user_id', 'users')->nullable();
            ForeignKeys::constrain($table, 'user_id', 'users', 'null');
            $table->string('kind', 20)->default('meeting');
            $table->string('title', 191);
            $table->text('description')->nullable();
            $table->string('location', 191)->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->boolean('all_day')->default(false);
            // Minutes before the start each reminder goes out.
            $table->json('reminders')->nullable();
            // Each change bumps it, so calendar apps replace their copy.
            $table->unsignedInteger('sequence')->default(0);
            $table->string('uid', 191)->unique();
            $table->nullableMorphs('sourceable');
            $table->timestamps();

            $table->index(['project_id', 'starts_at']);
            $table->index('starts_at');
        });

        Schema::create('event_attendees', function (Blueprint $table) {
            $table->id();
            ForeignKeys::column($table, 'event_id', 'events');
            ForeignKeys::constrain($table, 'event_id', 'events', 'cascade');
            ForeignKeys::column($table, 'user_id', 'users');
            ForeignKeys::constrain($table, 'user_id', 'users', 'cascade');
            $table->string('response', 10)->default('pending');
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();

            $table->unique(['event_id', 'user_id']);
        });

        Schema::create('reminders_sent', function (Blueprint $table) {
            $table->id();
            $table->morphs('remindable');
            ForeignKeys::column($table, 'user_id', 'users');
            ForeignKeys::constrain($table, 'user_id', 'users', 'cascade');
            // Which reminder: minutes before, or 'digest'.
            $table->string('slot', 20);
            $table->timestamp('sent_at');

            $table->unique(['remindable_type', 'remindable_id', 'user_id', 'slot'], 'reminders_sent_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reminders_sent');
        Schema::dropIfExists('event_attendees');
        Schema::dropIfExists('events');
    }
};
