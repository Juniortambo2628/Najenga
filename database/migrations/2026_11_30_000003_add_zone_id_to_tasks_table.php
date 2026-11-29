<?php

use App\Support\Migrations\ForeignKeys;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The zone a to-do is for (docs/plan-drawings.md, step 1.6). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            ForeignKeys::column($table, 'zone_id', 'project_zones')->nullable();
            ForeignKeys::constrain($table, 'zone_id', 'project_zones', 'null');
            $table->index(['zone_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropForeign(['zone_id']);
            $table->dropIndex(['zone_id', 'status']);
            $table->dropColumn('zone_id');
        });
    }
};
