<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A plan's floor (0 the ground floor, 1 the first floor, -1 a basement), so
 * the 3D view can stack a project's plans; and its doors and windows, each a
 * point on a wall (docs/plan-drawings.md, step 3.3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('floor_plans', function (Blueprint $table) {
            $table->smallInteger('level')->default(0)->after('title');
            $table->json('openings')->nullable()->after('rooms');
        });
    }

    public function down(): void
    {
        Schema::table('floor_plans', function (Blueprint $table) {
            $table->dropColumn(['level', 'openings']);
        });
    }
};
