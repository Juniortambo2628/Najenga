<?php

use App\Support\Migrations\ForeignKeys;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Which Google event is a person's copy of a to-do (the one it's given to). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('google_task_links', function (Blueprint $table) {
            $table->id();
            ForeignKeys::column($table, 'task_id', 'tasks');
            ForeignKeys::constrain($table, 'task_id', 'tasks', 'cascade');
            ForeignKeys::column($table, 'user_id', 'users');
            ForeignKeys::constrain($table, 'user_id', 'users', 'cascade');
            $table->string('google_event_id', 191);
            $table->string('etag', 191)->nullable();
            $table->timestamps();

            $table->unique(['task_id', 'user_id']);
            $table->index(['user_id', 'google_event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('google_task_links');
    }
};
