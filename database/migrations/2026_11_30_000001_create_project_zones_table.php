<?php

use App\Support\Migrations\ForeignKeys;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A project's parts (Kitchen, Living room, Garden), each with an optional
 * budget, and the zone a milestone, expense, photo or document is in
 * (docs/plan-drawings.md, phase 1). Deleting a zone leaves its records in the
 * project, without a zone.
 */
return new class extends Migration
{
    /** The tables whose records can be put in a zone. */
    private const ZONED = ['project_timelines', 'expenses', 'photos', 'documents'];

    public function up(): void
    {
        Schema::create('project_zones', function (Blueprint $table) {
            $table->id();
            ForeignKeys::column($table, 'project_id', 'projects');
            ForeignKeys::constrain($table, 'project_id', 'projects', 'cascade');
            $table->string('name', 191);
            $table->text('description')->nullable();
            $table->decimal('budget', 15, 2)->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->index(['project_id', 'position']);
        });

        foreach (self::ZONED as $name) {
            Schema::table($name, function (Blueprint $table) {
                ForeignKeys::column($table, 'zone_id', 'project_zones')->nullable();
                ForeignKeys::constrain($table, 'zone_id', 'project_zones', 'null');
                $table->index('zone_id');
            });
        }
    }

    public function down(): void
    {
        foreach (self::ZONED as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropForeign(['zone_id']);
                $table->dropIndex(['zone_id']);
                $table->dropColumn('zone_id');
            });
        }

        Schema::dropIfExists('project_zones');
    }
};
