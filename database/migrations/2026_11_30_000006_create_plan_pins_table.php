<?php

use App\Support\Migrations\ForeignKeys;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pins on a floor plan (docs/plan-drawings.md, step 2.4): an issue (which
 * opens a to-do), a photo taken there, or a note, at a point on the plan
 * (x and y from 0 to 1), in the zone of the room it falls in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plan_pins', function (Blueprint $table) {
            $table->id();
            ForeignKeys::column($table, 'floor_plan_id', 'floor_plans');
            ForeignKeys::constrain($table, 'floor_plan_id', 'floor_plans', 'cascade');
            ForeignKeys::column($table, 'user_id', 'users')->nullable();
            ForeignKeys::constrain($table, 'user_id', 'users', 'null');
            $table->string('kind', 10); // issue | photo | note
            $table->decimal('x', 6, 4);
            $table->decimal('y', 6, 4);
            $table->text('body')->nullable();
            ForeignKeys::column($table, 'photo_id', 'photos')->nullable();
            ForeignKeys::constrain($table, 'photo_id', 'photos', 'null');
            ForeignKeys::column($table, 'task_id', 'tasks')->nullable();
            ForeignKeys::constrain($table, 'task_id', 'tasks', 'null');
            ForeignKeys::column($table, 'zone_id', 'project_zones')->nullable();
            ForeignKeys::constrain($table, 'zone_id', 'project_zones', 'null');
            $table->string('room_key', 40)->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['floor_plan_id', 'kind']);
            $table->index('zone_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_pins');
    }
};
