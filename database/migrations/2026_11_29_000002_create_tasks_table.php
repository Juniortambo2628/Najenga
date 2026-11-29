<?php

use App\Support\Migrations\ForeignKeys;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The shared to-do list: a project's to-dos, who does each, and when it is due
 * (a date, and a time when there is one, in the display timezone).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            ForeignKeys::column($table, 'project_id', 'projects');
            ForeignKeys::constrain($table, 'project_id', 'projects', 'cascade');
            ForeignKeys::column($table, 'user_id', 'users')->nullable();
            ForeignKeys::constrain($table, 'user_id', 'users', 'null');
            ForeignKeys::column($table, 'assignee_id', 'users')->nullable();
            ForeignKeys::constrain($table, 'assignee_id', 'users', 'null');
            $table->string('title', 191);
            $table->text('notes')->nullable();
            $table->date('due_on')->nullable();
            $table->time('due_time')->nullable();
            $table->string('priority', 10)->default('normal');
            $table->string('status', 10)->default('open');
            $table->timestamp('completed_at')->nullable();
            ForeignKeys::column($table, 'completed_by', 'users')->nullable();
            ForeignKeys::constrain($table, 'completed_by', 'users', 'null');
            // Where a suggested to-do came from: a document, a receipt, a flight.
            $table->string('source', 20)->default('manual');
            $table->nullableMorphs('sourceable');
            $table->timestamps();

            $table->index(['project_id', 'status', 'due_on']);
            $table->index(['assignee_id', 'status']);
        });

        Schema::create('task_suggestions', function (Blueprint $table) {
            $table->id();
            ForeignKeys::column($table, 'project_id', 'projects')->nullable();
            ForeignKeys::constrain($table, 'project_id', 'projects', 'cascade');
            ForeignKeys::column($table, 'user_id', 'users');
            ForeignKeys::constrain($table, 'user_id', 'users', 'cascade');
            $table->string('kind', 20);
            $table->string('title', 191);
            $table->text('notes')->nullable();
            $table->date('due_on')->nullable();
            $table->time('due_time')->nullable();
            // A meeting or a flight is better as a calendar event than a to-do.
            $table->boolean('as_event')->default(false);
            $table->string('location', 191)->nullable();
            $table->nullableMorphs('sourceable');
            $table->string('source_label', 191)->nullable();
            // The same thing found twice (an upload read again) is one suggestion.
            $table->string('fingerprint', 64);
            $table->string('status', 10)->default('pending');
            ForeignKeys::column($table, 'task_id', 'tasks')->nullable();
            ForeignKeys::constrain($table, 'task_id', 'tasks', 'null');
            $table->timestamps();

            $table->unique(['user_id', 'fingerprint']);
            $table->index(['project_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_suggestions');
        Schema::dropIfExists('tasks');
    }
};
