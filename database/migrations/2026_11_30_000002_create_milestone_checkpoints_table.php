<?php

use App\Support\Migrations\ForeignKeys;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What must be true before a milestone counts as done: marked done by the
 * team (with a photo where it asks for one), then signed off by the project's
 * client (docs/plan-drawings.md, step 1.4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('milestone_checkpoints', function (Blueprint $table) {
            $table->id();
            ForeignKeys::column($table, 'project_timeline_id', 'project_timelines');
            ForeignKeys::constrain($table, 'project_timeline_id', 'project_timelines', 'cascade');
            $table->string('title', 191);
            $table->boolean('requires_photo')->default(false);
            ForeignKeys::column($table, 'photo_id', 'photos')->nullable();
            ForeignKeys::constrain($table, 'photo_id', 'photos', 'null');
            $table->text('note')->nullable();
            $table->timestamp('done_at')->nullable();
            ForeignKeys::column($table, 'done_by', 'users')->nullable();
            ForeignKeys::constrain($table, 'done_by', 'users', 'null');
            $table->timestamp('signed_off_at')->nullable();
            ForeignKeys::column($table, 'signed_off_by', 'users')->nullable();
            ForeignKeys::constrain($table, 'signed_off_by', 'users', 'null');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->index(['project_timeline_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('milestone_checkpoints');
    }
};
