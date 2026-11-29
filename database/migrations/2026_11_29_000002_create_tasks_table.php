<?php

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
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 191);
            $table->text('notes')->nullable();
            $table->date('due_on')->nullable();
            $table->time('due_time')->nullable();
            $table->string('priority', 10)->default('normal');
            $table->string('status', 10)->default('open');
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            // Where a suggested to-do came from: a document, a receipt, a flight.
            $table->string('source', 20)->default('manual');
            $table->nullableMorphs('sourceable');
            $table->timestamps();

            $table->index(['project_id', 'status', 'due_on']);
            $table->index(['assignee_id', 'status']);
        });

        Schema::create('task_suggestions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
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
            $table->foreignId('task_id')->nullable()->constrained()->nullOnDelete();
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
